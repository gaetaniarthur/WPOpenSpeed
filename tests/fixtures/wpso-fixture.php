<?php
/**
 * Test fixture (lab only): prints the kinds of markup WP Speed Open must handle, plus two markers the tests read:
 * whether the refresh header reached PHP, and a generation stamp (changes only when PHP renders the page).
 */
add_action('wp_enqueue_scripts', static function () {
    wp_enqueue_script('jquery');
    wp_enqueue_script('hoverIntent');
});
add_action('wp_head', static function () {
    echo '<script>window.wpsoHeadInline = 1;</script>' . "\n";
    echo '<script type="application/ld+json">{"@context":"https://schema.org","@type":"WebSite"}</script>' . "\n";
});
add_action('wp_body_open', static function () {
    echo '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-TEST" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>' . "\n";
});
add_action('wp_footer', static function () {
    echo '<script>window.wpsoFooterInline = 1;</script>' . "\n";
    echo '<script data-wpso-nodelay>window.wpsoKeep = 1;</script>' . "\n";
    echo '<!--wpso-hdr:' . (isset($_SERVER['HTTP_X_WPSO_REFRESH']) && $_SERVER['HTTP_X_WPSO_REFRESH'] !== '' ? 'SET' : 'none') . '-->';
    echo '<!--wpso-gen:' . esc_html(uniqid('', true)) . '-->';
}, 5);
