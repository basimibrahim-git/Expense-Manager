<?php
$current_page  = basename($_SERVER['PHP_SELF']);

$csp_nonce = base64_encode(random_bytes(16));
$GLOBALS['csp_nonce'] = $csp_nonce;

// Pages hold live, per-user figures: never serve them from the browser/proxy cache, so a page
// reached by Back or reopened after adding an expense or payment always shows current numbers
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
$csp = [
    'default-src'     => ["'self'"],
    'script-src'      => ["'self'", 'cdn.jsdelivr.net', "'nonce-{$csp_nonce}'"],
    'style-src'       => ["'self'", 'cdn.jsdelivr.net', "'unsafe-inline'"],
    'font-src'        => ["'self'", 'cdn.jsdelivr.net'],
    'img-src'         => ["'self'", 'data:', 'https://images.unsplash.com'],
    'connect-src'     => ["'self'"],
    'frame-src'       => ["'none'"],
    'frame-ancestors' => ["'none'"],
    'base-uri'        => ["'self'"],
    'form-action'     => ["'self'"],
];
// Per-page additions registered with Layout::allowCsp() (e.g. a third-party SDK on one page)
foreach (($GLOBALS['csp_extra'] ?? []) as $directive => $sources) {
    if (isset($csp[$directive])) {
        $csp[$directive] = array_values(array_unique(array_merge(array_diff($csp[$directive], ["'none'"]), $sources)));
    }
}
header('Content-Security-Policy: ' . implode('; ', array_map(
    function ($d, $s) { return $d . ' ' . implode(' ', $s); },
    array_keys($csp),
    $csp
)) . ';');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>
        <?php echo isset($page_title) && $page_title !== '' ? htmlspecialchars($page_title) . ' | ' : ''; ?>Expense Manager
    </title>
    <?php echo \App\Helpers\Layout::themeScript($csp_nonce); ?>

    <link rel="manifest" href="<?php echo BASE_URL; ?>manifest.json">
    <link rel="icon" type="image/png" sizes="192x192" href="<?php echo BASE_URL; ?>assets/icons/icon-192.png">
    <link rel="apple-touch-icon" href="<?php echo BASE_URL; ?>assets/icons/icon-192.png">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.4.0/css/all.min.css" integrity="sha384-iw3OoTErCYJJB9mCa8LNS2hbsQ7M3C0EpIsO/H5+EGAkPGc6rk+V8i04oW/K5xq0" crossorigin="anonymous">
    <link rel="stylesheet" href="<?php echo \App\Helpers\Layout::asset('css/style.css'); ?>">

    <script nonce="<?php echo $csp_nonce; ?>">
        // Theme and privacy switches. The saved values are applied by Layout::themeScript() and
        // Layout::bodyScript(); every change fires "displaychange" on document (charts listen to it).
        function saveDisplay(key, value) {
            try {
                localStorage.setItem(key, value);
            } catch (e) { /* storage blocked: the choice lasts for this page only */ }
        }

        // Labels of the buttons in the side menu
        function syncDisplayButtons() {
            const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
            const hidden = document.body.classList.contains('privacy-mode');
            const themeBtn = document.getElementById('themeToggleBtn');
            const privacyBtn = document.getElementById('privacyBtn');
            if (themeBtn) {
                themeBtn.innerHTML = dark
                    ? '<i class="fa-solid fa-sun me-1" aria-hidden="true"></i> Light Mode'
                    : '<i class="fa-solid fa-moon me-1" aria-hidden="true"></i> Dark Mode';
            }
            if (privacyBtn) {
                privacyBtn.innerHTML = (hidden
                    ? '<i class="fa-solid fa-eye-slash me-1" aria-hidden="true"></i>'
                    : '<i class="fa-solid fa-eye me-1" aria-hidden="true"></i>')
                    + ' <span class="visually-hidden">Hide amounts: </span>' + (hidden ? 'Hidden' : 'Visible');
                privacyBtn.setAttribute('aria-pressed', hidden ? 'true' : 'false');
                privacyBtn.title = hidden ? 'Amounts are hidden. Select to show them.' : 'Amounts are visible. Select to hide them.';
            }
        }

        function displayChanged() {
            syncDisplayButtons();
            document.dispatchEvent(new CustomEvent('displaychange'));
        }

        function toggleTheme() {
            const dark = document.documentElement.getAttribute('data-bs-theme') !== 'dark';
            document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
            document.body.classList.toggle('theme-night', dark);
            document.body.classList.toggle('theme-afternoon', !dark);
            saveDisplay('userTheme', dark ? 'theme-night' : 'theme-afternoon');
            displayChanged();
        }

        function togglePrivacy() {
            const hidden = document.body.classList.toggle('privacy-mode');
            saveDisplay('privacyMode', hidden ? 'true' : 'false');
            displayChanged();
        }
    </script>
</head>

<body>
    <?php echo \App\Helpers\Layout::bodyScript($csp_nonce); ?>

    <div class="dashboard-wrapper">
