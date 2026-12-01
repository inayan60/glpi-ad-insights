"""Offline runner checks; no Jenkins or Active Directory connection is made."""
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
RUNNER = ROOT / "runner" / "Query-AdPassword.ps1"
PIPELINE = ROOT / "runner" / "Jenkinsfile"
HARNESS = Path(__file__).with_name("Test-AdPasswordRunner.ps1")


def embedded_script():
    pipeline = PIPELINE.read_text(encoding="utf-8")
    match = re.search(r"text: '''(.*?)'''", pipeline, flags=re.DOTALL)
    if not match:
        raise AssertionError("Missing self-contained PowerShell script")
    # The generator escapes only backslashes and single quotes for Groovy.
    return re.sub(r"\\([\\'])", lambda m: m.group(1), match.group(1))


class RunnerTests(unittest.TestCase):
    def test_embedded_script_is_identical(self):
        self.assertEqual(embedded_script(), RUNNER.read_text(encoding="utf-8"))

    def test_pipeline_safety_contract(self):
        p = PIPELINE.read_text(encoding="utf-8")
        for name in ("USERNAME", "REQUEST_ID", "REQUESTED_BY", "QUERY_TYPE", "DIRECTORY_SERVER"):
            self.assertIn("string(name: '" + name + "'", p)
        self.assertIn("disableConcurrentBuilds()", p)
        self.assertIn("def agentLabel = 'adconsulta-lab'", p)
        self.assertIn('$env:COMPUTERNAME -cne $env:ADCONSULTA_AGENT_HOST', p)
        self.assertIn('-ne $env:ADCONSULTA_AGENT_SID', p)
        self.assertIn("node(agentLabel)", p)
        self.assertLess(p.index("timeout(time:"), p.index("node(agentLabel)"))
        self.assertLess(p.index("deleteDir()"), p.index("writeFile file:"))
        self.assertIn("archiveArtifacts artifacts: 'resultado.json'", p)
        self.assertIn("artifactNumToKeepStr: '20'", p)
        command = re.search(r"bat\(script: '([^']+)'", p).group(1)
        self.assertNotIn("params.", command)
        self.assertNotIn("%", command)
        self.assertNotIn("$", command)
        self.assertIn("-NoProfile -NonInteractive", command)
        self.assertNotIn("checkout", p)
        self.assertNotIn("-Credential", p)
        self.assertIn("Get-ADUser -Filter {Enabled -eq $true -and PasswordNeverExpires -eq $false}", embedded_script())
        self.assertIn("'QUERY_TYPE=' + (params.QUERY_TYPE ?: 'single')", p)
        self.assertIn("string(name: 'QUERY_TYPE', defaultValue: 'single'", p)
        self.assertIn("timeout(time: 3, unit: 'MINUTES')", p)
        self.assertIn("daysToKeepStr: '7', numToKeepStr: '20'", p)
        self.assertIn("-ResultSetSize 5001", embedded_script())
        self.assertIn("'DIRECTORY_SERVER=' + (params.DIRECTORY_SERVER ?: '')", p)
        self.assertLess(embedded_script().index("throw 'Directory endpoint mismatch.'"), embedded_script().index('Get-ADUser'))

    def test_exact_workspace_cleanup(self):
        p = PIPELINE.read_text(encoding="utf-8")
        match = re.search(r"powershell\(returnStatus: true, script: '''(.*?)'''\)", p, re.DOTALL)
        self.assertIsNotNone(match)
        script = match.group(1)
        self.assertNotIn('-Recurse', script)
        self.assertNotIn('params.', script)
        self.assertIn("Remove-Item -LiteralPath $resultPath -Force -ErrorAction Stop", script)
        self.assertRegex(p, r"archiveArtifacts[^\n]+\n\s*}\n\s*} catch \(failure\)")
        self.assertIn('archiveFailure = failure\n                    throw failure\n                } finally {', p)
        self.assertIn("error('Workspace resultado.json cleanup failed.')", p)
        self.assertLess(p.index('archiveArtifacts artifacts:'), p.index('def cleanupStatus'))
        powershell = shutil.which('powershell.exe')
        if powershell is None:
            self.skipTest('Windows PowerShell 5.1 is not installed')
        scratch = os.environ.get('TMPDIR')
        self.assertTrue(scratch and Path(scratch).is_dir())
        with tempfile.TemporaryDirectory(prefix='ad-cleanup-offline-', dir=scratch) as d:
            root = Path(d)
            command = root / 'Cleanup.ps1'
            command.write_text(script, encoding='utf-8')
            target = root / 'resultado.json'
            neighbor = root / 'keep.json'
            archived = root / 'archive'
            archived.mkdir()
            (archived / 'resultado.json').write_text('archived fixture', encoding='utf-8')
            neighbor.write_text('unrelated fixture', encoding='utf-8')
            target.write_text('workspace fixture', encoding='utf-8')
            for _ in range(2):  # deletion then absent-file idempotence
                result = subprocess.run([powershell, '-NoProfile', '-NonInteractive', '-File', str(command)], cwd=d, capture_output=True, text=True, errors='replace', timeout=20)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertFalse(target.exists())
                self.assertEqual(neighbor.read_text(), 'unrelated fixture')
                self.assertEqual((archived / 'resultado.json').read_text(), 'archived fixture')
            # A locked file must surface a cleanup failure, not silently pass.
            locked = script.replace("$ErrorActionPreference = 'Stop'", "$ErrorActionPreference = 'Stop'\n$lock = [IO.File]::Open((Join-Path (Get-Location).Path 'resultado.json'), 'OpenOrCreate', 'ReadWrite', 'None')")
            command.write_text(locked, encoding='utf-8')
            result = subprocess.run([powershell, '-NoProfile', '-NonInteractive', '-File', str(command)], cwd=d, capture_output=True, text=True, errors='replace', timeout=20)
            self.assertNotEqual(result.returncode, 0)
            self.assertTrue(target.exists())

    def test_real_windows_powershell_51_standalone_and_embedded(self):
        powershell = shutil.which("powershell.exe")
        if powershell is None:
            self.skipTest("Windows PowerShell 5.1 is not installed")
        scratch = os.environ.get("TMPDIR")
        if not scratch or not Path(scratch).is_dir():
            self.fail("TMPDIR must point to the authorized existing scratch directory")
        with tempfile.TemporaryDirectory(prefix="ad-runner-offline-", dir=scratch) as d:
            embedded = Path(d) / "Embedded-Query.ps1"
            embedded.write_text(embedded_script(), encoding="utf-8")
            for script in (RUNNER, embedded):
                with self.subTest(script=script.name):
                    result = subprocess.run(
                        [powershell, "-NoLogo", "-NoProfile", "-NonInteractive",
                         "-ExecutionPolicy", "Bypass", "-File", str(HARNESS),
                         "-RunnerPath", str(script), "-ScratchRoot", d],
                        capture_output=True, text=True, timeout=60,
                    )
                    self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                    self.assertIn("PASS: PowerShell 5.1", result.stdout)
                    print(result.stdout.strip())


if __name__ == "__main__":
    unittest.main()
