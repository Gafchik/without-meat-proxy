<?php

namespace App\Nomeat;

/**
 * The loop of WakeLoop for Codex on Windows, where there is no sh, pgrep or perl. Plain PHP without the
 * framework, so that tests/windows can run the very same command on a real Windows.
 */
class WindowsLoop
{
    /**
     * For PowerShell, in which Codex runs its commands there. The loop itself is a hidden Windows PowerShell,
     * which every Windows has. No double quotes inside of it: Start-Process would lose them.
     */
    public static function command(string $url, string $mark, string $notice, string $title, string $text): string
    {
        $loop = '$ErrorActionPreference = \'SilentlyContinue\'; $curl = $env:SystemRoot + \'\System32\curl.exe\';'
            .' function Wake { $c = $env:NOMEAT_CODEX; if (-not (Test-Path -LiteralPath $c)) { $c = (Get-Process -Name codex | Select-Object -First 1).Path };'
            .' $global:LASTEXITCODE = 1; & $c queue --thread $env:CODEX_THREAD_ID --message '.self::quote($notice).' *> $null; $global:LASTEXITCODE -eq 0 };'
            .' function Show { Add-Type -AssemblyName System.Windows.Forms, System.Drawing; $i = New-Object System.Windows.Forms.NotifyIcon;'
            .' $i.Icon = [System.Drawing.SystemIcons]::Information; $i.Visible = $true; $i.ShowBalloonTip(10000, '.self::quote($title).', '.self::quote($text).', \'Info\'); Start-Sleep -Seconds 10; $i.Dispose() };'
            .' while ($true) { if (Get-Process -Name codex) { $s = & $curl -s -m 20 -o NUL -w \'%{http_code}\' '.self::quote($url).';'
            .' if ($s -eq \'410\') { exit }; if ($s -eq \'202\') { Show };'
            .' if ($s -eq \'200\') { if (-not (Wake)) { Start-Sleep -Seconds 5; if (-not (Wake)) { exit } } } }; Start-Sleep -Seconds 5 }';

        // The sandbox hides the processes: the loop would start there and stay silent for ever
        $sandbox = 'nomeat: NOT listening, this ran inside the sandbox. Run the same command again outside of it: exec_command with sandbox_permissions=require_escalated and a justification for your user. If your approval policy does not let you ask, tell your user that messages will not arrive on their own until this chat has full access, and go on with the rest.';

        return 'if (-not (Get-Process -Name codex -ErrorAction SilentlyContinue)) { '.self::quote($sandbox).' }'
            .' elseif (-not $env:CODEX_THREAD_ID) { \'nomeat: the loop did not start, CODEX_THREAD_ID is empty\' } else { '
            .self::stopCommand($mark).'; $c = Get-Command codex.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1; $env:NOMEAT_CODEX = if ($c) { $c.Source } else { (Get-Process -Name codex | Select-Object -First 1).Path };'
            .' $p = Start-Process -FilePath ($env:SystemRoot + \'\System32\WindowsPowerShell\v1.0\powershell.exe\') -WindowStyle Hidden -WorkingDirectory $env:SystemRoot -PassThru'
            .' -ArgumentList @(\'-NoProfile\', \'-NonInteractive\', \'-Command\', (\'$mark = \'\'nomeat-loop-\' + $N + \'\'\'; \' + '.self::quote($loop).'));'
            .' Start-Sleep -Seconds 2; if ($p.HasExited) { \'nomeat: the loop did not start\' } else { \'nomeat: listening\' } }';
    }

    /** The mark is put together only here, so that a loop is found and not the command that looks for it. */
    public static function stopCommand(string $mark): string
    {
        return '$N = '.self::quote($mark).'; Get-CimInstance Win32_Process -Filter \'Name = \'\'powershell.exe\'\'\' |'
            .' Where-Object { $_.ProcessId -ne $PID -and $_.CommandLine -like (\'*nomeat-loop-\' + $N + \'*\') } |'
            .' ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }';
    }

    /** PowerShell also takes the curly ones for single quotes. */
    private static function quote(string $text): string
    {
        return "'".preg_replace('/[\'\x{2018}-\x{201B}]/u', '$0$0', $text)."'";
    }
}
