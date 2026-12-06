<?php
// Iisang footer para shared ang header at page scripts ng Engineer.
$engineerJsFiles = is_array($engineerJsFiles ?? null) ? $engineerJsFiles : [];
$sharedJsFiles = [
    '/codesamplecaps/assets/js/app-window-guard.js',
    '/codesamplecaps/SHARED/header/core/operations-header.js',
    '/codesamplecaps/ENGINEER/common/js/engineer-common.js',
    '/codesamplecaps/SHARED/toast/js/toast.js?v=20261206-1',
    '/codesamplecaps/SHARED/toast/js/notification-tracker.js?v=20261130-1',
    '/codesamplecaps/ENGINEER/common/js/engineer-notifications.js?v=20261206-2',
    '/codesamplecaps/SHARED/auth/js/session-timeout.js',
    '/codesamplecaps/SHARED/auth/js/logout-confirm.js?v=20261125-2',
];
$allEngineerJsFiles = array_values(array_unique(array_merge($sharedJsFiles, $engineerJsFiles)));
?>
</div>
<?php foreach ($allEngineerJsFiles as $jsFile): ?>
    <script src="<?php echo htmlspecialchars((string)$jsFile, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php endforeach; ?>
</body>
</html>
