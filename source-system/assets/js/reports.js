(function () {
    'use strict';

    function hasReportsPage() {
        return document.body && document.body.classList.contains('reports-page');
    }

    function textOf(selector, root) {
        var node = (root || document).querySelector(selector);
        return node ? (node.textContent || '').trim() : '';
    }

    function formatDateForFile(d) {
        var yyyy = String(d.getFullYear());
        var mm = String(d.getMonth() + 1).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        var hh = String(d.getHours()).padStart(2, '0');
        var mi = String(d.getMinutes()).padStart(2, '0');
        return yyyy + mm + dd + '-' + hh + mi;
    }

    function slugifyName(name) {
        return (name || 'report')
            .toLowerCase()
            .replace(/\s+/g, '-')
            .replace(/[^a-z0-9\-_]+/g, '')
            .replace(/-+/g, '-')
            .replace(/^-|-$/g, '') || 'report';
    }

    function getReportTitle() {
        return textOf('.dashboard-header h1') || 'تقرير';
    }

    function getReportFileBase() {
        var path = (window.location.pathname || '').split('/').pop() || 'reports';
        var cleanPath = path.replace(/\.php$/i, '');
        return cleanPath + '-' + formatDateForFile(new Date());
    }

    function buildStatsTableHtml() {
        var cards = document.querySelectorAll('.dashboard-content .stats-grid .stat-card');
        if (!cards.length) {
            return '';
        }

        var rows = '';
        cards.forEach(function (card) {
            var title = textOf('.stat-title', card);
            var value = textOf('.stat-value', card);
            var trend = textOf('.stat-trend', card);
            if (!title && !value) {
                return;
            }
            rows += '<tr><td>' + title + '</td><td>' + value + '</td><td>' + trend + '</td></tr>';
        });

        if (!rows) {
            return '';
        }

        return [
            '<section class="export-section">',
            '<h2>ملخص المؤشرات</h2>',
            '<table>',
            '<thead><tr><th>المؤشر</th><th>القيمة</th><th>ملاحظة</th></tr></thead>',
            '<tbody>',
            rows,
            '</tbody>',
            '</table>',
            '</section>'
        ].join('');
    }

    function buildTablesHtml() {
        var sections = '';
        var panels = document.querySelectorAll('.dashboard-content .panel');

        panels.forEach(function (panel) {
            if (panel.classList.contains('reports-nav-panel')) {
                return;
            }

            var table = panel.querySelector('table');
            if (!table) {
                return;
            }

            var headerText = textOf('.panel-header', panel) || 'جدول';
            sections += [
                '<section class="export-section">',
                '<h2>' + headerText + '</h2>',
                table.outerHTML,
                '</section>'
            ].join('');
        });

        return sections;
    }

    function buildExportDocument(title) {
        var nowLabel = new Date().toLocaleString('ar-EG');
        var statsHtml = buildStatsTableHtml();
        var tablesHtml = buildTablesHtml();

        if (!statsHtml && !tablesHtml) {
            return '';
        }

        return [
            '<!doctype html>',
            '<html lang="ar" dir="rtl">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1.0">',
            '<title>' + title + '</title>',
            '<style>',
            'body{font-family:Cairo,Tajawal,Arial,sans-serif;margin:20px;color:#0f172a;background:#fff;}',
            '.head{margin-bottom:16px;padding-bottom:10px;border-bottom:2px solid #0f766e;}',
            '.head h1{margin:0 0 6px;font-size:24px;}',
            '.head p{margin:0;color:#475569;font-size:13px;}',
            '.export-section{margin:18px 0;}',
            '.export-section h2{margin:0 0 10px;font-size:16px;color:#0f766e;}',
            'table{width:100%;border-collapse:collapse;font-size:13px;}',
            'th,td{border:1px solid #dbe2ea;padding:8px 10px;text-align:right;vertical-align:top;}',
            'th{background:#f1f5f9;color:#334155;font-weight:700;}',
            'tbody tr:nth-child(even){background:#f8fafc;}',
            '</style>',
            '</head>',
            '<body>',
            '<div class="head">',
            '<h1>' + title + '</h1>',
            '<p>تاريخ التصدير: ' + nowLabel + '</p>',
            '</div>',
            statsHtml,
            tablesHtml,
            '</body>',
            '</html>'
        ].join('');
    }

    function downloadBlob(content, fileName, mimeType) {
        var blob = new Blob(['\ufeff', content], { type: mimeType });
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    function exportExcel() {
        var title = getReportTitle();
        var html = buildExportDocument(title);
        if (!html) {
            alert('لا توجد بيانات قابلة للتصدير حالياً.');
            return;
        }
        downloadBlob(
            html,
            slugifyName(getReportFileBase()) + '.xls',
            'application/vnd.ms-excel;charset=utf-8'
        );
    }

    function exportPdf() {
        var title = getReportTitle();
        var html = buildExportDocument(title);
        if (!html) {
            alert('لا توجد بيانات قابلة للتصدير حالياً.');
            return;
        }

        var win = window.open('', '_blank', 'noopener,noreferrer,width=1200,height=860');
        if (!win) {
            alert('المتصفح منع نافذة التصدير. فعّل النوافذ المنبثقة ثم أعد المحاولة.');
            return;
        }

        var autoPrintScript = [
            '<script>',
            'window.addEventListener("load", function(){',
            'setTimeout(function(){ window.print(); }, 250);',
            '});',
            '<\/script>'
        ].join('');

        win.document.open();
        win.document.write(html.replace('</body>', autoPrintScript + '</body>'));
        win.document.close();
        win.focus();
    }

    function setBusy(button, busy) {
        if (!button) {
            return;
        }
        if (busy) {
            button.dataset.label = button.textContent || '';
            button.disabled = true;
            button.textContent = '...جاري التنفيذ';
            return;
        }
        button.disabled = false;
        button.textContent = button.dataset.label || button.textContent;
    }

    function handleAction(button) {
        var action = button.getAttribute('data-report-action');
        if (!action) {
            return;
        }

        setBusy(button, true);

        try {
            if (action === 'excel') {
                exportExcel();
            } else if (action === 'pdf') {
                exportPdf();
            }
        } finally {
            setTimeout(function () {
                setBusy(button, false);
            }, 400);
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!hasReportsPage()) {
            return;
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-report-action]');
            if (!button) {
                return;
            }
            event.preventDefault();
            handleAction(button);
        });
    });
})();
