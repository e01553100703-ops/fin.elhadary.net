        </main>
    </div>
</div>
<?php $invVer = @filemtime(__DIR__ . '/../assets/js/invoice.js') ?: time(); ?>
<script src="<?= $baseUrl; ?>/assets/js/invoice.js?v=<?= $invVer; ?>"></script>
<script src="<?= $baseUrl; ?>/assets/js/ui.js"></script>
</body>
</html>
