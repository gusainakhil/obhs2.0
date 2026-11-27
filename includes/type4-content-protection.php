<?php
if ((int) ($_SESSION['type'] ?? 0) !== 4) {
    return;
}
?>
<style id="type4-content-protection-style">
    /* Type-4 users may view reports, but may not use report export controls. */
    .btn-export,
    .export-buttons,
    .export-btn-group,
    #printButton,
    #excelButton,
    #downloadAllButton,
    #downloadAllExcelButton,
    button[onclick*="print" i],
    button[onclick*="export" i],
    a[download],
    a[href*="download" i],
    a[href*="excel" i],
    a[href*="print" i] {
        display: none !important;
    }

    @media print {
        html, body, body * {
            display: none !important;
            visibility: hidden !important;
        }
    }
</style>
<script id="type4-content-protection-script">
    (() => {
        const blockedMessage = 'Download, print, screenshot and right-click are disabled for this account.';

        const blockAction = (event) => {
            event.preventDefault();
            event.stopPropagation();
            return false;
        };

        document.addEventListener('contextmenu', blockAction, true);
        document.addEventListener('dragstart', blockAction, true);

        document.addEventListener('keydown', (event) => {
            const key = String(event.key || '').toLowerCase();
            const modifier = event.ctrlKey || event.metaKey;
            const blockedShortcut = modifier && ['p', 's', 'u'].includes(key);
            const browserScreenshotShortcut = modifier && event.shiftKey && ['3', '4', '5', 's'].includes(key);
            const printScreen = key === 'printscreen' || event.code === 'PrintScreen';

            if (blockedShortcut || browserScreenshotShortcut || printScreen) {
                blockAction(event);

                if (printScreen && navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText('').catch(() => {});
                }

                alert(blockedMessage);
            }
        }, true);

        window.print = () => alert(blockedMessage);
    })();
</script>
