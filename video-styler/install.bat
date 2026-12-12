@echo off
REM One-time setup on Windows: installs Python and ffmpeg if missing, then Whisper.
cd /d "%~dp0"
set PY=%LOCALAPPDATA%\Programs\Python\Python312\python.exe
if not exist "%PY%" (
  echo Installing Python 3.12 ...
  winget install -e --id Python.Python.3.12 --scope user --accept-source-agreements --accept-package-agreements
)
if not exist "%PY%" (
  echo Python install failed. Tell Claude what the screen shows.
  pause
  exit /b 1
)
where ffmpeg >nul 2>nul || winget install -e --id Gyan.FFmpeg --accept-source-agreements --accept-package-agreements
"%PY%" -m venv .venv
call .venv\Scripts\activate.bat
python -m pip install --upgrade pip
pip install -r requirements.txt
mkdir inbox 2>nul
mkdir output 2>nul
echo.
echo Done. Close this window, then run start.bat
pause
