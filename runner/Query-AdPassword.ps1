#requires -Version 5.1
[CmdletBinding()]
param(
    [AllowEmptyString()][string]$Username = $env:USERNAME_TO_QUERY,
    [AllowEmptyString()][string]$RequestId = $env:REQUEST_ID,
    [AllowEmptyString()][string]$RequestedBy = $env:REQUESTED_BY,
    [AllowEmptyString()][string]$DirectoryServer = $env:DIRECTORY_SERVER,
    [AllowEmptyString()][string]$QueryType = $(if ([string]::IsNullOrEmpty($env:QUERY_TYPE)) { 'single' } else { $env:QUERY_TYPE })
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

function Convert-SafeFileTimeUtc {
    param($Value)
    [long]$parsed = 0
    if ($null -eq $Value -or -not [long]::TryParse([string]$Value, [ref]$parsed)) { return $null }
    if ($parsed -le 0 -or $parsed -eq [long]::MaxValue) { return $null }
    try {
        return [DateTime]::FromFileTimeUtc($parsed).ToString('o', [Globalization.CultureInfo]::InvariantCulture)
    } catch { return $null }
}

function Convert-AdPasswordData {
    param($User)
    [long]$lastSet = -1
    $hasLastSet = $null -ne $User.pwdLastSet -and [long]::TryParse([string]$User.pwdLastSet, [ref]$lastSet)
    $mustChange = $hasLastSet -and $lastSet -eq 0
    $neverExpires = [bool]$User.PasswordNeverExpires
    $expiry = Convert-SafeFileTimeUtc $User.'msDS-UserPasswordExpiryTimeComputed'
    $expiryState = 'unavailable'
    if ($mustChange) {
        $expiryState = 'must_change'
        $expiry = $null
    } elseif ($neverExpires) {
        $expiryState = 'never'
        $expiry = $null
    } elseif ($null -ne $expiry) {
        $expiryState = 'date'
    }
    # A computed MaxValue alone is NOT proof of PasswordNeverExpires (e.g. smartcard).
    return [ordered]@{
        name = [string]$User.Name
        sam_account_name = [string]$User.SamAccountName
        enabled = [bool]$User.Enabled
        password_never_expires = $neverExpires
        password_expired = [bool]$User.PasswordExpired
        must_change_password = [bool]$mustChange
        last_password_change_utc = Convert-SafeFileTimeUtc $User.pwdLastSet
        password_expiry_utc = $expiry
        expiry_state = $expiryState
    }
}

$result = [ordered]@{
    schema_version = 1
    request_id = $RequestId
    query_username = $Username
    status = 'error'
    queried_at = [DateTime]::UtcNow.ToString('o', [Globalization.CultureInfo]::InvariantCulture)
    data = $null
    error = $null
}
if ($QueryType -ceq 'report') {
    $result.query_type = 'report'
    $result.query_username = ''
}
$errorCode = 'AD_QUERY_FAILED'
$errorMessage = 'Unable to read the directory. Contact the service operator.'

try {
    if ($RequestId -cnotmatch '\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z') {
        $errorCode = 'INVALID_REQUEST_ID'
        $errorMessage = 'REQUEST_ID must be a canonical UUID.'
        throw 'Invalid request identifier.'
    }
    if ($QueryType -cnotin @('single', 'report')) {
        $errorCode = 'INVALID_QUERY_TYPE'
        $errorMessage = 'QUERY_TYPE must be single or report.'
        throw 'Invalid query type.'
    }
    if (($QueryType -ceq 'single' -and $Username -cnotmatch '\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z') -or
        ($QueryType -ceq 'report' -and -not [string]::IsNullOrEmpty($Username))) {
        $errorCode = 'INVALID_USERNAME'
        $errorMessage = 'USERNAME has an invalid format.'
        throw 'Invalid username.'
    }
    # This is audit metadata only, never an authorization claim.
    if ([string]::IsNullOrWhiteSpace($RequestedBy) -or $RequestedBy.Length -gt 128 -or $RequestedBy -match '[\x00-\x1f\x7f]') {
        $errorCode = 'INVALID_REQUESTED_BY'
        $errorMessage = 'REQUESTED_BY must identify the GLPI requester.'
        throw 'Invalid audit identity.'
    }

    $errorCode = 'AD_MODULE_UNAVAILABLE'
    $errorMessage = 'The ActiveDirectory module is unavailable on the agent.'
    Import-Module ActiveDirectory -ErrorAction Stop

    $errorCode = 'AD_QUERY_FAILED'
    $errorMessage = 'Unable to read the directory. Contact the service operator.'
    $operatorServer = $env:ADCONSULTA_DIRECTORY_SERVER
    if ([string]::IsNullOrWhiteSpace($operatorServer) -or $operatorServer -cnotmatch '\A[A-Za-z0-9][A-Za-z0-9.-]{0,252}\z') {
        $errorCode = 'INVALID_DIRECTORY_SERVER'
        $errorMessage = 'The operator must configure a directory endpoint.'
        throw 'Directory endpoint is not configured.'
    }
    if ([string]::IsNullOrWhiteSpace($DirectoryServer) -or $DirectoryServer -cne $operatorServer) {
        $errorCode = 'DIRECTORY_SERVER_MISMATCH'
        $errorMessage = 'The requested directory endpoint does not match the operator configuration.'
        throw 'Directory endpoint mismatch.'
    }
    # Operator-selected DC; AD cmdlets use ADWS on 9389 automatically. -Server's port selects
    # the directory instance behind ADWS, not the ADWS transport port.
    # Use the agent service identity, never supplied credentials.
    # The strict allowlist above also excludes LDAP filter metacharacters.
    if ($QueryType -ceq 'report') {
        $users = @(Get-ADUser -Filter {Enabled -eq $true -and PasswordNeverExpires -eq $false} `
            -Server $directoryServer -ResultSetSize 5001 `
            -Properties Name, DisplayName, sAMAccountName, Enabled, PasswordNeverExpires, PasswordExpired, pwdLastSet, 'msDS-UserPasswordExpiryTimeComputed' `
            -ErrorAction Stop)
        if ($users.Count -gt 5000) {
            $errorCode = 'RESULT_LIMIT_EXCEEDED'
            $errorMessage = 'The directory report exceeds the 5000-user limit; no partial report is returned.'
            throw 'Report limit exceeded.'
        }
        # Keep eligible accounts without a date (must_change/unavailable); total includes them.
        $rows = @(foreach ($user in $users) {
            $row = Convert-AdPasswordData $user
            $row.display_name = [string]$user.DisplayName
            [pscustomobject]$row
        })
        $rows = @($rows | Sort-Object @{Expression = { $null -eq $_.password_expiry_utc }}, password_expiry_utc, sam_account_name)
        $result.data = [ordered]@{ rows = $rows; total = $rows.Count; directory_server = $DirectoryServer }
        $result.status = 'ok'
    } else {
    $users = @(Get-ADUser -LDAPFilter ('(sAMAccountName={0})' -f $Username) `
        -Server $directoryServer -ResultSetSize 2 `
        -Properties Name, sAMAccountName, Enabled, PasswordNeverExpires, PasswordExpired, pwdLastSet, 'msDS-UserPasswordExpiryTimeComputed', LockedOut, lastLogon, badPasswordTime, lockoutTime `
        -ErrorAction Stop)

    if ($users.Count -eq 0) {
        $result.status = 'not_found'
    } elseif ($users.Count -ne 1) {
        $errorCode = 'AMBIGUOUS_RESULT'
        $errorMessage = 'The directory returned an ambiguous result.'
        throw 'Ambiguous directory response.'
    } else {
        $result.data = Convert-AdPasswordData $users[0]
        # Snapshot from the existing DC, not domain-wide history or workstation telemetry.
        $result.data.locked_out = [bool]$users[0].LockedOut
        $result.data.last_logon_utc = Convert-SafeFileTimeUtc $users[0].lastLogon
        $result.data.last_bad_password_utc = Convert-SafeFileTimeUtc $users[0].badPasswordTime
        $result.data.account_lockout_utc = Convert-SafeFileTimeUtc $users[0].lockoutTime
        $result.data.directory_server = $directoryServer
        $result.status = 'ok'
    }
    }
} catch {
    # Never serialize exception text: it can include directory PII and infrastructure details.
    $result.status = 'error'
    $result.data = $null
    $result.error = [ordered]@{ code = $errorCode; message = $errorMessage }
}

# Fixed output path, UTF-8 without BOM, no console output containing PII.
$json = $result | ConvertTo-Json -Depth 5 -Compress
[IO.File]::WriteAllText((Join-Path $PSScriptRoot 'resultado.json'), $json, (New-Object Text.UTF8Encoding($false)))
# Application errors are carried by the JSON contract. I/O failures still fail the build.
