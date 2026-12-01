#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$RunnerPath,
    [Parameter(Mandatory = $true)][string]$ScratchRoot
)
Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'
$tokens = $null
$parseErrors = $null
$null = [Management.Automation.Language.Parser]::ParseFile($RunnerPath, [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count) { throw 'PowerShell parse failed.' }
$work = Join-Path $ScratchRoot ('ad-runner-test-' + [guid]::NewGuid().ToString())
$null = New-Item -ItemType Directory -Path $work
$target = Join-Path $work 'Query-AdPassword.ps1'
Copy-Item -LiteralPath $RunnerPath -Destination $target
$global:AdRunnerchecks = 0
$global:AdRunnercalls = 0
$global:AdRunnermoduleFail = $false
$global:AdRunnerqueryFail = $false
$global:AdRunnerfixture = @()
$global:AdRunnerExpectedUsername = 'test.user'
$global:AdRunnerExpectedType = 'single'
$global:AdRunnermoduleCalls = 0
$env:ADCONSULTA_DIRECTORY_SERVER = 'dc.example.invalid'
$validId = 'a0b1c2d3-1111-4222-8333-0123456789ab'

function Assert-True {
    param([bool]$Condition, [string]$Message)
    if (-not $Condition) { throw $Message }
    $global:AdRunnerchecks++
}

# These functions shadow real cmdlets. No module load or network/AD access occurs.
function Import-Module {
    [CmdletBinding()]param([string]$Name)
    $global:AdRunnermoduleCalls++
    Assert-True ($Name -eq 'ActiveDirectory') 'Unexpected module.'
    if ($global:AdRunnermoduleFail) { throw 'SENSITIVE fake module failure' }
}
function Get-ADUser {
    [CmdletBinding()]param([string]$LDAPFilter, [scriptblock]$Filter, [string]$Server, [int]$ResultSetSize, [string[]]$Properties)
    $global:AdRunnercalls++
    if ($global:AdRunnerExpectedType -ceq 'report') {
        Assert-True ([string]$Filter -ceq 'Enabled -eq $true -and PasswordNeverExpires -eq $false') 'Wrong report eligibility filter.'
        Assert-True ([string]::IsNullOrEmpty($LDAPFilter)) 'Report used LDAP username filter.'
        Assert-True ($ResultSetSize -eq 5001) 'Report not bounded at 5001.'
        Assert-True ($Properties -contains 'DisplayName') 'Missing DisplayName.'
    } else {
        Assert-True ($LDAPFilter -ceq ('(sAMAccountName={0})' -f $global:AdRunnerExpectedUsername)) 'Not an exact allowlisted username lookup.'
        Assert-True ($ResultSetSize -eq 2) 'Unbounded query.'
    }
    Assert-True ($Server -eq 'dc.example.invalid') 'Wrong AD endpoint/instance port.'
    Assert-True ($Properties -contains 'pwdLastSet' -and $Properties -contains 'msDS-UserPasswordExpiryTimeComputed') 'Missing attributes.'
    if ($global:AdRunnerqueryFail) {
        # Simulate a provider emitting a partial page before it fails.
        $global:AdRunnerfixture
        throw 'SENSITIVE fake LDAP failure'
    }
    return $global:AdRunnerfixture
}
function New-Fixture {
    return [pscustomobject]@{
        Name = ('Jo' + [char]0x00e3 + 'o Teste')
        SamAccountName = 'test.user'
        DisplayName = ('Jo' + [char]0x00e3 + 'o Display')
        Enabled = $true
        PasswordNeverExpires = $false
        PasswordExpired = $false
        LockedOut = $false
        lastLogon = [DateTime]::Parse('2026-01-15T12:00:00Z').ToUniversalTime().ToFileTimeUtc()
        badPasswordTime = 0
        lockoutTime = 0
        pwdLastSet = [DateTime]::Parse('2026-01-01T00:00:00Z').ToUniversalTime().ToFileTimeUtc()
        'msDS-UserPasswordExpiryTimeComputed' = [DateTime]::Parse('2026-02-01T00:00:00Z').ToUniversalTime().ToFileTimeUtc()
    }
}
function Invoke-Case {
    param([string]$User = 'test.user', [string]$Id = $validId, [string]$By = 'glpi-42', [switch]$FromEnvironment, [string]$Type = 'single', [AllowEmptyString()][string]$ExpectedServer = 'dc.example.invalid')
    $global:AdRunnerExpectedUsername = $User
    $global:AdRunnerExpectedType = $Type
    if ($FromEnvironment) {
        $saved = @($env:USERNAME_TO_QUERY, $env:REQUEST_ID, $env:REQUESTED_BY, $env:QUERY_TYPE, $env:DIRECTORY_SERVER)
        try {
            $env:USERNAME_TO_QUERY = $User
            $env:REQUEST_ID = $Id
            $env:REQUESTED_BY = $By
            $env:QUERY_TYPE = $Type
            $env:DIRECTORY_SERVER = $ExpectedServer
            $output = @(& $target)
        } finally {
            $env:USERNAME_TO_QUERY = $saved[0]
            $env:REQUEST_ID = $saved[1]
            $env:REQUESTED_BY = $saved[2]
            $env:QUERY_TYPE = $saved[3]
            $env:DIRECTORY_SERVER = $saved[4]
        }
    } else {
        $output = @(& $target -Username $User -RequestId $Id -RequestedBy $By -QueryType $Type -DirectoryServer $ExpectedServer)
    }
    Assert-True ($output.Count -eq 0) 'PII or unwanted console output.'
    $file = Join-Path $work 'resultado.json'
    $bytes = [IO.File]::ReadAllBytes($file)
    Assert-True (-not ($bytes.Length -ge 3 -and $bytes[0] -eq 239 -and $bytes[1] -eq 187 -and $bytes[2] -eq 191)) 'BOM found.'
    $raw = [IO.File]::ReadAllText($file, (New-Object Text.UTF8Encoding($false, $true)))
    Assert-True (-not $raw.Contains('SENSITIVE')) 'Exception leaked.'
    $r = $raw | ConvertFrom-Json
    Assert-True ($r.schema_version -eq 1) 'Wrong schema version.'
    $expectedUser = if ($Type -ceq 'report') { '' } else { $User }
    Assert-True ($r.request_id -ceq $Id -and $r.query_username -ceq $expectedUser) 'Lost correlation.'
    Assert-True ($r.queried_at -match '\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z\z') 'Timestamp not explicit UTC.'
    $keys = @($r.PSObject.Properties.Name | Sort-Object)
    $expectedKeys = if ($Type -ceq 'report') { 'data,error,queried_at,query_type,query_username,request_id,schema_version,status' } else { 'data,error,queried_at,query_username,request_id,schema_version,status' }
    Assert-True (($keys -join ',') -eq $expectedKeys) 'Unexpected root contract.'
    return $r
}

try {
    $global:AdRunnerfixture = @(New-Fixture)
    $r = Invoke-Case
    Assert-True ($r.status -eq 'ok' -and $null -eq $r.error) ('Normal result failed: ' + ($r | ConvertTo-Json -Compress -Depth 5))
    Assert-True ($r.data.name -ceq $global:AdRunnerfixture[0].Name) 'UTF-8 name damaged.'
    Assert-True ($r.data.expiry_state -eq 'date') 'Expected date.'
    Assert-True ($r.data.last_password_change_utc -eq '2026-01-01T00:00:00.0000000Z') 'Wrong last change UTC.'
    Assert-True ($r.data.password_expiry_utc -eq '2026-02-01T00:00:00.0000000Z') 'Wrong expiry UTC.'
    Assert-True ($r.data.enabled -is [bool] -and $r.data.must_change_password -is [bool]) 'Not JSON booleans.'
    Assert-True ((@($r.data.PSObject.Properties.Name | Sort-Object) -join ',') -eq 'account_lockout_utc,directory_server,enabled,expiry_state,last_bad_password_utc,last_logon_utc,last_password_change_utc,locked_out,must_change_password,name,password_expired,password_expiry_utc,password_never_expires,sam_account_name') 'Wrong data contract.'

    foreach ($accepted in @('a', 'Z.valid_-1', ('a' * 64))) {
        $r = Invoke-Case -User $accepted -Id $validId.ToUpperInvariant() -FromEnvironment
        Assert-True ($r.status -eq 'ok') 'Valid boundary/environment input rejected.'
    }

    $global:AdRunnerfixture[0].pwdLastSet = 0
    $global:AdRunnerfixture[0].PasswordNeverExpires = $true
    $r = Invoke-Case
    Assert-True ($r.data.must_change_password -and $r.data.expiry_state -eq 'must_change') 'Must-change precedence failed.'
    Assert-True ($null -eq $r.data.last_password_change_utc -and $null -eq $r.data.password_expiry_utc) 'Zero became a date.'

    $global:AdRunnerfixture = @(New-Fixture)
    $global:AdRunnerfixture[0].PasswordNeverExpires = $true
    $r = Invoke-Case
    Assert-True ($r.data.expiry_state -eq 'never' -and $null -eq $r.data.password_expiry_utc) 'Never-expire flag failed.'

    foreach ($computed in @(0, [long]::MaxValue)) {
        $global:AdRunnerfixture = @(New-Fixture)
        $global:AdRunnerfixture[0].'msDS-UserPasswordExpiryTimeComputed' = $computed
        $r = Invoke-Case
        Assert-True ($r.data.expiry_state -eq 'unavailable' -and -not $r.data.must_change_password) 'Computed sentinel became never/must-change.'
        Assert-True ($r.data.last_password_change_utc -eq '2026-01-01T00:00:00.0000000Z') 'Computed sentinel damaged last change.'
    }

    foreach ($sentinel in @($null, 0, -1, [long]::MaxValue, ([long]::MaxValue - 1), 'invalid')) {
        $global:AdRunnerfixture = @(New-Fixture)
        $global:AdRunnerfixture[0].'msDS-UserPasswordExpiryTimeComputed' = $sentinel
        $global:AdRunnerfixture[0].pwdLastSet = $sentinel
        $r = Invoke-Case
        $expected = if ($null -ne $sentinel -and [string]$sentinel -eq '0') { 'must_change' } else { 'unavailable' }
        Assert-True ($r.data.expiry_state -eq $expected) 'Sentinel misclassified (including smartcard MaxValue).'
        Assert-True ($null -eq $r.data.password_expiry_utc -and $null -eq $r.data.last_password_change_utc) 'Invalid FileTime converted.'
        Assert-True (-not $r.data.password_never_expires) 'Computed sentinel changed never-expire flag.'
    }

    $global:AdRunnerfixture = @(New-Fixture)
    $global:AdRunnerfixture[0].Enabled = $false
    $global:AdRunnerfixture[0].PasswordExpired = $true
    $r = Invoke-Case
    Assert-True (-not $r.data.enabled -and $r.data.password_expired) 'AD boolean flags lost.'

    $global:AdRunnerfixture = @()
    $r = Invoke-Case
    Assert-True ($r.status -eq 'not_found' -and $null -eq $r.data -and $null -eq $r.error) 'Not-found contract failed.'
    $global:AdRunnerfixture = @(New-Fixture; New-Fixture)
    $r = Invoke-Case
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'AMBIGUOUS_RESULT') 'Ambiguous lookup accepted.'

    $global:AdRunnerqueryFail = $true
    $r = Invoke-Case
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'AD_QUERY_FAILED' -and $null -eq $r.data) 'Query failure not contained.'
    $global:AdRunnerqueryFail = $false
    $global:AdRunnermoduleFail = $true
    $r = Invoke-Case
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'AD_MODULE_UNAVAILABLE') 'Module failure not contained.'
    $global:AdRunnermoduleFail = $false

    $before = $global:AdRunnercalls
    foreach ($badUser in @('', '-bad', 'domain\user', 'user@domain', '*', 'a)(objectClass=*)', 'with space', "valid`n", ('a' * 65))) {
        $r = Invoke-Case -User $badUser
        Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'INVALID_USERNAME') 'Invalid username accepted.'
    }
    foreach ($badId in @('', 'bad', '{a0b1c2d3-1111-4222-8333-0123456789ab}', ($validId + "`n"))) {
        $r = Invoke-Case -Id $badId
        Assert-True ($r.error.code -eq 'INVALID_REQUEST_ID') 'Invalid UUID accepted.'
    }
    foreach ($badBy in @('', "glpi`n42", ('x' * 129))) {
        $r = Invoke-Case -By $badBy
        Assert-True ($r.error.code -eq 'INVALID_REQUESTED_BY') 'Invalid audit identity accepted.'
    }
    Assert-True ($global:AdRunnercalls -eq $before) 'Invalid request reached AD.'
    $legacyChecks = $global:AdRunnerchecks
    Assert-True ($legacyChecks -eq 393) 'Legacy 393 assertions changed.'

    # The default must work without QUERY_TYPE in the environment.
    $global:AdRunnerfixture = @(New-Fixture)
    $r = Invoke-Case -Type '' -FromEnvironment
    Assert-True ($r.status -eq 'ok') 'Absent environment query type did not default to single.'

    foreach ($count in @(0, 1, 5000)) {
        $global:AdRunnerfixture = @(for ($i = 0; $i -lt $count; $i++) { New-Fixture })
        $r = Invoke-Case -User '' -Type report -FromEnvironment
        Assert-True ($r.status -eq 'ok' -and $null -eq $r.error -and $r.query_type -ceq 'report') 'Report failed.'
        Assert-True ($r.data.rows -is [array] -and $r.data.rows.Count -eq $count -and $r.data.total -eq $count) 'Report rows must always be an array with exact total.'
        Assert-True ($r.data.directory_server -ceq 'dc.example.invalid') 'Report lost DC provenance.'
        if ($count -gt 0) {
            Assert-True ($r.data.rows[0].display_name -ceq $global:AdRunnerfixture[0].DisplayName) 'DisplayName UTF-8 damaged.'
            Assert-True ((@($r.data.rows[0].PSObject.Properties.Name | Sort-Object) -join ',') -eq 'display_name,enabled,expiry_state,last_password_change_utc,must_change_password,name,password_expired,password_expiry_utc,password_never_expires,sam_account_name') 'Wrong report row contract.'
        }
    }

    $a = New-Fixture; $a.SamAccountName = 'a'
    $b = New-Fixture; $b.SamAccountName = 'b'
    $early = New-Fixture; $early.SamAccountName = 'early'
    $early.'msDS-UserPasswordExpiryTimeComputed' = [DateTime]::Parse('2025-12-01T00:00:00Z').ToUniversalTime().ToFileTimeUtc()
    $must = New-Fixture; $must.SamAccountName = 'must'; $must.pwdLastSet = 0
    $missing = New-Fixture; $missing.SamAccountName = 'missing'; $missing.DisplayName = $null
    $missing.'msDS-UserPasswordExpiryTimeComputed' = [long]::MaxValue
    $global:AdRunnerfixture = @($must, $b, $missing, $a, $early)
    $r = Invoke-Case -User '' -Type report
    Assert-True (($r.data.rows.sam_account_name -join ',') -ceq 'early,a,b,missing,must') 'Report date/null/tie ordering failed.'
    Assert-True ($r.data.total -eq 5) 'Accounts without dates were excluded.'
    Assert-True ($r.data.rows[3].expiry_state -eq 'unavailable' -and $null -eq $r.data.rows[3].password_expiry_utc -and $r.data.rows[3].display_name -ceq '') 'Missing expiry/display mishandled.'
    Assert-True ($r.data.rows[4].expiry_state -eq 'must_change' -and $null -eq $r.data.rows[4].password_expiry_utc) 'Report must-change lost.'

    foreach ($sentinel in @($null, 0, -1, [long]::MaxValue, ([long]::MaxValue - 1), 'invalid')) {
        $item = New-Fixture
        $item.'msDS-UserPasswordExpiryTimeComputed' = $sentinel
        $global:AdRunnerfixture = @($item)
        $r = Invoke-Case -User '' -Type report
        Assert-True ($r.status -eq 'ok' -and $r.data.rows[0].expiry_state -eq 'unavailable' -and $null -eq $r.data.rows[0].password_expiry_utc) 'Report sentinel converted to date.'
    }

    $global:AdRunnerfixture = @(for ($i = 0; $i -lt 5001; $i++) { New-Fixture })
    $r = Invoke-Case -User '' -Type report
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'RESULT_LIMIT_EXCEEDED' -and $null -eq $r.data) 'Oversize report truncated/accepted.'

    $global:AdRunnerfixture = @(New-Fixture)
    $global:AdRunnerqueryFail = $true
    $r = Invoke-Case -User '' -Type report
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'AD_QUERY_FAILED' -and $null -eq $r.data) 'Partial report leaked on query failure.'
    $global:AdRunnerqueryFail = $false
    $global:AdRunnermoduleFail = $true
    $r = Invoke-Case -User '' -Type report
    Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'AD_MODULE_UNAVAILABLE' -and $null -eq $r.data) 'Report module failure mishandled.'
    $global:AdRunnermoduleFail = $false

    $before = $global:AdRunnercalls
    $modulesBefore = $global:AdRunnermoduleCalls
    foreach ($badType in @('', 'REPORT', 'reports', "report`n")) {
        $r = Invoke-Case -Type $badType
        Assert-True ($r.error.code -eq 'INVALID_QUERY_TYPE') 'Invalid query type accepted.'
    }
    foreach ($badUser in @('test.user', ' ', '*', "`n")) {
        $r = Invoke-Case -Type report -User $badUser
        Assert-True ($r.error.code -eq 'INVALID_USERNAME' -and $null -eq $r.data) 'Report accepted username.'
    }
    foreach ($badId in @('', 'bad', '{a0b1c2d3-1111-4222-8333-0123456789ab}', ($validId + "`n"))) {
        $r = Invoke-Case -Type report -User '' -Id $badId
        Assert-True ($r.error.code -eq 'INVALID_REQUEST_ID') 'Report accepted bad UUID.'
    }
    foreach ($badBy in @('', "glpi`n42", ('x' * 129))) {
        $r = Invoke-Case -Type report -User '' -By $badBy
        Assert-True ($r.error.code -eq 'INVALID_REQUESTED_BY') 'Report accepted bad audit identity.'
    }
    $r = Invoke-Case -User '*'
    Assert-True ($r.error.code -eq 'INVALID_USERNAME') 'Single validation failed.'
    Assert-True ($global:AdRunnercalls -eq $before -and $global:AdRunnermoduleCalls -eq $modulesBefore) 'Invalid input reached module/AD.'
    $global:AdRunnerfixture = @(New-Fixture)
    $r = Invoke-Case
    Assert-True ($r.data.locked_out -is [bool] -and -not $r.data.locked_out) 'Unlocked account misrepresented.'
    Assert-True ($r.data.last_logon_utc -eq '2026-01-15T12:00:00.0000000Z') 'Wrong last logon UTC.'
    Assert-True ($null -eq $r.data.last_bad_password_utc -and $null -eq $r.data.account_lockout_utc) 'Absent security timestamps became dates.'
    Assert-True ($r.data.directory_server -eq 'dc.example.invalid') 'Lost DC provenance.'
    $global:AdRunnerfixture[0].LockedOut = $true
    $global:AdRunnerfixture[0].lockoutTime = $global:AdRunnerfixture[0].lastLogon
    $global:AdRunnerfixture[0].badPasswordTime = $global:AdRunnerfixture[0].lastLogon
    $r = Invoke-Case
    Assert-True ($r.data.locked_out -eq $true) 'Locked account misrepresented.'
    Assert-True ($r.data.account_lockout_utc -eq $r.data.last_logon_utc -and $r.data.last_bad_password_utc -eq $r.data.last_logon_utc) 'Security dates damaged.'
    $before = $global:AdRunnercalls
    foreach ($badEndpoint in @('', 'bad host', '../dc', 'dc.example.invalid:9389')) {
        $env:ADCONSULTA_DIRECTORY_SERVER = $badEndpoint
        $r = Invoke-Case
        Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'INVALID_DIRECTORY_SERVER') 'Invalid endpoint accepted.'
    }
    Assert-True ($global:AdRunnercalls -eq $before) 'Invalid endpoint reached AD.'
    $env:ADCONSULTA_DIRECTORY_SERVER = 'dc.example.invalid'
    foreach ($type in @('single', 'report')) {
        $before = $global:AdRunnercalls
        $user = if ($type -ceq 'report') { '' } else { 'test.user' }
        foreach ($server in @('', 'other.example.invalid', 'bad host')) {
            foreach ($viaEnv in @($false, $true)) {
                $r = Invoke-Case -User $user -Type $type -ExpectedServer $server -FromEnvironment:$viaEnv
                Assert-True ($r.status -eq 'error' -and $r.error.code -eq 'DIRECTORY_SERVER_MISMATCH' -and $null -eq $r.data) 'Mismatched request endpoint accepted.'
                Assert-True ($global:AdRunnercalls -eq $before) 'Mismatched request endpoint reached Get-ADUser.'
            }
        }
    }
    Write-Output ('PASS: PowerShell {0}; {1} legacy assertions; {2} total assertions; no AD/network calls.' -f $PSVersionTable.PSVersion, $legacyChecks, $global:AdRunnerchecks)
} finally {
    Remove-Item -LiteralPath $work -Recurse -Force
    Remove-Variable -Name 'AdRunner*' -Scope Global
}
