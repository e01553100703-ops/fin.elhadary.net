# ElHadary FIN Mobile

تطبيق Flutter للربط مع `mobile-api` الخاصة بنظام ElHadary FIN.

## التشغيل السريع

```bash
flutter pub get
flutter run --dart-define=API_BASE_URL=https://fin.elhadary.net/mobile-api/index.php --dart-define=REGISTER_URL=https://fin.elhadary.net/add/register.php
```

## متغيرات البيئة

- `API_BASE_URL`
  مثال الإنتاج: `https://fin.elhadary.net/mobile-api/index.php`
- `REGISTER_URL`
  مثال الإنتاج: `https://fin.elhadary.net/add/register.php`
- `DEVICE_NAME`
  القيمة الافتراضية: `ElHadary FIN`

## بناء أندرويد Release

- انسخ `android/key.properties.example` إلى `android/key.properties`
- ضع ملف `upload-keystore.jks` داخل `android/app/`
- بعدها:

```bash
flutter build apk --release
```
