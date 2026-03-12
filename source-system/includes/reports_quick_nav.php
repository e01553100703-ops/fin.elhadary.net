<?php

$reportsQuickLinks = [
    ['key' => 'reports', 'url' => $baseUrl . '/reports.php', 'emoji' => '📦', 'title' => 'حركة المخازن', 'desc' => 'دخول وخروج المنتجات'],
    ['key' => 'reports_products', 'url' => $baseUrl . '/reports_products.php', 'emoji' => '🧱', 'title' => 'تقارير المنتجات', 'desc' => 'الأكثر حركة وربحية'],
    ['key' => 'reports_sales', 'url' => $baseUrl . '/reports_sales.php', 'emoji' => '🛍️', 'title' => 'تقارير المبيعات', 'desc' => 'الفواتير والتحصيل'],
    ['key' => 'reports_profit', 'url' => $baseUrl . '/reports_profit.php', 'emoji' => '💹', 'title' => 'الأرباح والتدفقات', 'desc' => 'صافي الربح والسيولة'],
    ['key' => 'reports_purchases', 'url' => $baseUrl . '/reports_purchases.php', 'emoji' => '📥', 'title' => 'تقارير المشتريات', 'desc' => 'الطلبات والموردون'],
    ['key' => 'reports_expenses', 'url' => $baseUrl . '/reports_expenses.php', 'emoji' => '💸', 'title' => 'تقارير المصروفات', 'desc' => 'المصروف اليومي والتصنيفات'],
    ['key' => 'reports_clients', 'url' => $baseUrl . '/reports_clients.php', 'emoji' => '👤', 'title' => 'تقارير العملاء', 'desc' => 'الديون والتحصيل'],
    ['key' => 'reports_suppliers', 'url' => $baseUrl . '/reports_suppliers.php', 'emoji' => '🤝', 'title' => 'تقارير الموردين', 'desc' => 'الالتزامات والمدفوعات'],
    ['key' => 'reports_invoice_profit', 'url' => $baseUrl . '/reports_invoice_profit.php', 'emoji' => '🧾', 'title' => 'ربحية الفواتير', 'desc' => 'هامش ربح كل فاتورة'],
];
?>
<section class="panel reports-nav-panel">
    <header class="panel-header">مركز التقارير</header>
    <div class="panel-body">
        <div class="reports-actions-row">
            <button type="button" class="secondary-btn reports-export-btn" data-report-action="excel">📊 تصدير Excel</button>
            <button type="button" class="primary-btn reports-export-btn" data-report-action="pdf">🖨️ تصدير PDF</button>
        </div>
        <div class="reports-nav-grid">
            <?php foreach ($reportsQuickLinks as $reportLink): ?>
                <?php $isActiveReport = $activePage === $reportLink['key']; ?>
                <a class="reports-nav-card<?= $isActiveReport ? ' active' : ''; ?>" href="<?= sanitize($reportLink['url']); ?>">
                    <span class="reports-nav-icon" aria-hidden="true"><?= $reportLink['emoji']; ?></span>
                    <span class="reports-nav-title"><?= sanitize($reportLink['title']); ?></span>
                    <span class="reports-nav-desc"><?= sanitize($reportLink['desc']); ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
