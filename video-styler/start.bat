@echo off
REM Watches the Drive Inbox folder: drop a video there, the styled video appears in Output.
REM Restarts by itself after an error or a program update, and starts with Windows.
cd /d "%~dp0"
set STARTUP=%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\video-styler.cmd
if not exist "%STARTUP%" (
  echo @start "Video Styler" /min cmd /c "%~dp0start.bat"> "%STARTUP%"
  echo Added to Windows startup.
)
set PATH=%LOCALAPPDATA%\Microsoft\WinGet\Links;%PATH%
for /d %%d in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\Gyan.FFmpeg*") do for /d %%e in ("%%d\ffmpeg-*") do set PATH=%%e\bin;%PATH%
call .venv\Scripts\activate.bat
:loop
python styler.py --watch
timeout /t 5 /nobreak >nul
goto loop
