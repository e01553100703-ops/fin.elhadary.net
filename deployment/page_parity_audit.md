# Page Parity Audit

Date: 2026-03-11

## Meaning

- `مطابق محليًا`: موجود في كود Flutter الحالي.
- `مطابق حيًا`: يعمل حاليًا على السيرفر أيضًا.
- `جزئي`: موجود لكن ليس مطابقًا 100% لسلوك الويب أو يعتمد على fallback.
- `غير منقول`: لا يوجد مقابل مباشر له داخل التطبيق.
- `محجوب بسبب السيرفر`: موجود محليًا لكن الـ `mobile-api` المرفوعة على السيرفر أقدم.

## Auth

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `index.php` | دخول العميل بالكود + المستخدم + كلمة المرور | `مطابق محليًا` + `مطابق حيًا` | يعمل من التطبيق |
| `login.php` | دخول ويب | `مطابق محليًا` | تم نقله كشاشة Flutter |
| `admin_login.php` | دخول إداري منفصل | `غير منقول` | التطبيق يعتمد دخول موحد |
| `logout.php` | تسجيل خروج | `مطابق محليًا` + `مطابق حيًا` | موجود في الحساب |
| `add/register.php` | إنشاء حساب | `جزئي` | يفتح كرابط خارجي من التطبيق، وليس flow native |

## Dashboard

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `dashboard.php` | لوحة التحكم | `مطابق محليًا` + `مطابق حيًا` | يعمل |

## Clients

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `clients.php` | قائمة العملاء | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `client.php` | تفاصيل العميل | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `client_search.php` | بحث عميل | `مطابق محليًا` | البحث مدمج داخل صفحات التطبيق |

## Suppliers

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `suppliers.php` | قائمة الموردين | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `supplier.php` | تفاصيل المورد | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `supplier_search.php` | بحث مورد | `مطابق محليًا` | البحث مدمج داخل الصفحة |

## Inventory / Products

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `inventory.php` | قائمة المخزون/المنتجات | `مطابق محليًا` + `مطابق حيًا` | الأساسي يعمل |
| `barcode_lookup.php` | البحث بالباركود | `مطابق محليًا` + `محجوب بسبب السيرفر` | الكاميرا موجودة، لكن الربط الحي يعتمد تحديث API |
| `product_barcode.php` | طباعة/معاينة الباركود | `مطابق محليًا` + `محجوب بسبب السيرفر` | التطبيق فيه معاينة، السيرفر الحالي ينقصه route |
| `product_qr.php` | طباعة/معاينة QR | `مطابق محليًا` + `محجوب بسبب السيرفر` | مثل الباركود |
| `product_serials.php` | السيريالات | `مطابق محليًا` + `محجوب بسبب السيرفر` | التطبيق فيه شاشة كاملة |

## Cash

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `cash.php` | الصناديق والحركات | `جزئي` | قائمة الصناديق تعمل حيًا، لكن تفاصيل الصندوق route ناقصة على السيرفر. أضفت fallback داخل التطبيق لفتح ملخص الصندوق بدل الخطأ |

## Sales

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `sales.php` | قائمة المبيعات | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `sale_create.php` | إنشاء بيع | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `sale_edit.php` | تعديل بيع | `مطابق محليًا` | موجود محليًا، يحتاج تأكيد حي بعد رفع آخر API |
| `invoice_print.php` | طباعة فاتورة بيع | `مطابق محليًا` + `محجوب بسبب السيرفر` | شاشة الطباعة موجودة لكن route الحية ناقصة |

## Purchases

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `purchases.php` | قائمة المشتريات | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `purchase_create.php` | إنشاء شراء | `مطابق محليًا` + `مطابق حيًا` | يعمل |
| `purchase_edit.php` | تعديل شراء | `مطابق محليًا` | موجود محليًا، يحتاج تأكيد حي بعد رفع آخر API |
| `invoice_print.php` | طباعة فاتورة شراء | `مطابق محليًا` + `محجوب بسبب السيرفر` | شاشة الطباعة موجودة لكن route الحية ناقصة |

## Expenses

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `expenses.php` | قائمة المصروفات | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `expense_create.php` | إنشاء/تعديل مصروف | `مطابق محليًا` + `محجوب بسبب السيرفر` | موجود محليًا |

## Employees

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `employees.php` | قائمة الموظفين | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `employee.php` | تفاصيل الموظف | `مطابق محليًا` + `محجوب بسبب السيرفر` | التطبيق يشمل التفاصيل والسلف والزيادات |

## Reports

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `reports.php` | مدخل التقارير | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `reports_sales.php` | تقرير المبيعات | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_purchases.php` | تقرير المشتريات | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_expenses.php` | تقرير المصروفات | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_products.php` | تقرير المنتجات | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_clients.php` | تقرير العملاء | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_suppliers.php` | تقرير الموردين | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_profit.php` | تقرير الأرباح | `مطابق محليًا` + `محجوب بسبب السيرفر` | |
| `reports_invoice_profit.php` | تقرير ربحية الفواتير | `مطابق محليًا` + `محجوب بسبب السيرفر` | |

## Settings / Logs / Chat

| Web page | Purpose | Mobile status | Notes |
|---|---|---|---|
| `settings.php` | إعدادات النظام | `جزئي` + `محجوب بسبب السيرفر` | محليًا يوجد users/password/printing/maintenance، لكنه ليس نسخة 100% من كل إعدادات الويب |
| `logs.php` | سجل النشاط | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |
| `chat.php` | الدردشة الداخلية | `مطابق محليًا` + `محجوب بسبب السيرفر` | route غير موجودة حيًا |

## Non-UI / Backend / Setup files

| Web file | Status | Notes |
|---|---|---|
| `api_auth.php` | غير مطلوب كصفحة موبايل | تم استبداله بطبقة `mobile-api` |
| `config.php` | غير مطلوب كموبايل | إعداد خادم |
| `add/client_schema.sql` | غير مطلوب كموبايل | بنية قاعدة البيانات |
| `add/db_config.php` | غير مطلوب كموبايل | إعداد تأسيس |
| `add/pricing.php` | غير منقول | ليس جزءًا من التدفق المحاسبي الأساسي في التطبيق |
| `add/setup_db.php` | غير مطلوب كموبايل | تأسيس قاعدة |

## Overall

### Works now on the live server

- login
- dashboard
- clients
- products basic
- sales basic
- purchases basic
- cash accounts list

### Implemented locally but blocked by old server API

- suppliers
- expenses
- employees
- settings
- logs
- reports
- chat
- barcode / qr / serials
- invoice print
- cash account details

### Still partial by design

- registration is external, not native
- admin login is not a separate mobile flow
- settings are functional but not a literal 1:1 copy of every web option

## Main blocker to parity

The biggest remaining gap is not Flutter code anymore.
It is the old `mobile-api` folder still deployed on the server.

Until the server receives the current local `mobile-api/` version, many app pages will stay hidden or fallback-only even though their Flutter code already exists.
