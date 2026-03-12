# Windows Auto Publish Setup

This project uses GitHub Actions to build Windows release ZIP and publish it directly to the server.

## 1) Required repository secrets

Add these secrets in GitHub:

- `RELEASE_SSH_HOST` (example: `fin.elhadary.net`)
- `RELEASE_SSH_USER` (example: `myserver`)
- `RELEASE_SSH_PASSWORD`
- `RELEASE_BASE_URL` (optional, default: `https://fin.elhadary.net`)

## 2) Run the workflow manually

From GitHub:

1. Open `Actions`
2. Select `Build Windows Release`
3. Click `Run workflow`

## 3) Expected outputs

- Artifact ZIP generated in the workflow run.
- Auto-upload to:
  - `/var/www/html/uploads/app-releases/windows/...`
  - `/var/www/html/downloads/finmobile_windows_v{version}_b{build}_...zip`
- Auto-create active `windows` record in `mobile_app_releases` (force update enabled).

## 4) Verification endpoints

- Download page: `https://fin.elhadary.net/downloads.php`
- Version check API:
  - `https://fin.elhadary.net/mobile-api/index.php/app-version?platform=windows&version=1.0.0&build=1`

