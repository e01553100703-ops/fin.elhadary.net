# Live API Gap Report

Date: 2026-03-11
Host checked: `https://fin.elhadary.net/mobile-api/index.php`
Client used: `code=420`, `username=admin`

## Summary

The Flutter app is ahead of the `mobile-api` version currently deployed on the server.
Core routes are available, but many newer feature routes return `404` with:

`المسار المطلوب غير موجود.`

This is why several pages in the app fail to read data even though their Flutter code exists locally.

## Working routes

- `GET /dashboard`
- `GET /clients`
- `GET /products`
- `GET /cash-accounts`
- `GET /sales`
- `GET /purchases`
- `POST /auth/login`
- `GET /auth/me`

## Missing routes on the live server

- `GET /suppliers`
- `GET /expenses`
- `GET /employees`
- `GET /settings`
- `GET /settings/users`
- `GET /logs`
- `GET /reports/overview`
- `GET /reports/meta`
- `GET /chat`
- `GET /products/{id}/barcode`
- `GET /products/{id}/qr`
- `GET /products/{id}/serials`
- `GET /sales/{id}/print`
- `GET /purchases/{id}/print`

## Root cause

The deployed `mobile-api` folder on the server does not match the current local project version.
The mobile app expects endpoints that are present locally in this workspace, but those routes are not yet active on the server.

## Immediate fix

Upload the current `mobile-api/` folder from this workspace to the server and replace the older deployed copy.

After upload:

1. clear PHP opcache if needed
2. recheck the missing endpoints above
3. reopen the mobile app and retest those pages
