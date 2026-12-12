@echo off
REM Installs Google Drive for desktop so the Drive Inbox/Output folders appear on this laptop.
winget install -e --id Google.GoogleDrive --accept-source-agreements --accept-package-agreements
echo.
echo Done. Open "Google Drive" from the Start menu and sign in with your Google account.
pause
