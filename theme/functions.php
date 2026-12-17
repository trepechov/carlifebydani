<?php

require_once 'constants.php';

add_theme_support('post-thumbnails');

function wpdocs_carlifebydani_scripts()
{
    // `strategy => defer` on everything below except `gtag`: GTmetrix (2026-09-05,
    // report 7ksv4vEw) flagged all of these by exact handle/URL as render-blocking
    // resources (2,990ms potential savings) — none of them gate first paint, so none
    // need to block the parser. See docs/plans/2026-09-05-002-fix-onsite-seo-performance-plan.md.
    // Self-hosted Sofia Sans (theme/fonts/sofia-sans/), replacing the fonts.googleapis.com
    // @import that used to chain behind style.min.css. See docs/plans/2026-09-21-003-fix-onsite-performance-plan.md.
    //
    // $ver on every enqueue below is load-bearing, not decorative: none of these
    // calls previously passed one, so every asset URL was byte-identical across
    // deploys and Cloudflare/browsers had nothing to bust their cache on — a
    // deploy could land on the origin while every visitor kept getting the old
    // file indefinitely. Tying $ver to the theme's own Version header means every
    // release bump (already required by docs/DEPLOYMENT.md) now also forces a
    // fresh fetch of every enqueued asset.
    $theme_version = wp_get_theme()->get('Version');

    wp_enqueue_style('theme-fonts', get_stylesheet_directory_uri() . '/css/fonts.css', [], $theme_version);
    wp_enqueue_style('theme-css', get_stylesheet_directory_uri() . '/css/style.min.css', [], $theme_version);
    wp_enqueue_style('glightbox-css', get_stylesheet_directory_uri() . '/css/glightbox.min.css', [], $theme_version);
    wp_enqueue_style('cookieconsent-css', get_stylesheet_directory_uri() . '/css/cookieconsent.min.css', [], $theme_version);
    // gtag.js is the GTM bootstrap snippet (sets dataLayer, records gtm.start,
    // inserts the actual gtm.js tag which is already loaded with j.async=true).
    // Google's own install instructions call for this outer snippet to run
    // synchronously as early in <head> as possible — deferring it would push
    // back gtm.start and skew every page's timing/early-interaction analytics.
    // Left un-deferred deliberately; not part of this fix.
    wp_enqueue_script('gtag', get_stylesheet_directory_uri() . '/js/gtag.js', [], $theme_version);
    wp_enqueue_script('glightbox', get_stylesheet_directory_uri() . '/js/glightbox.min.js', [], $theme_version, ['strategy' => 'defer']);
    wp_enqueue_script('glightbox-init', get_stylesheet_directory_uri() . '/js/glightbox.init.js', ['glightbox', 'jquery'], $theme_version, ['strategy' => 'defer']);
    wp_enqueue_script('cookieconsent', get_stylesheet_directory_uri() . '/js/cookieconsent.min.js', [], $theme_version, ['strategy' => 'defer', 'in_footer' => true]);
    wp_enqueue_script('cookieconsent-init', get_stylesheet_directory_uri() . '/js/cookieconsent.init.js', ['cookieconsent'], $theme_version, ['strategy' => 'defer', 'in_footer' => true]);
    wp_enqueue_script('ev-news-tracking', get_stylesheet_directory_uri() . '/js/ev-news-tracking.js', [], $theme_version, ['strategy' => 'defer', 'in_footer' => true]);
    wp_enqueue_script('ev-news-voting', get_stylesheet_directory_uri() . '/js/ev-news-voting.js', [], $theme_version, ['strategy' => 'defer', 'in_footer' => true]);
    // REST root for the first-party vote/click endpoints (EV News Automator ≥ 1.4.0, ENA_Votes).
    // Printed once, before the first of the two scripts that read it.
    wp_add_inline_script('ev-news-tracking', 'window.enaVotes=' . wp_json_encode(['root' => esc_url_raw(rest_url('ena/v1/'))]) . ';', 'before');
    wp_enqueue_script('ogimageloader-init', get_stylesheet_directory_uri() . '/js/ogimageloader.init.js', ['jquery'], $theme_version, ['strategy' => 'defer']);
    wp_localize_script('ogimageloader-init', 'ogProxy', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('fetch_og_image_nonce'),
    ]);
};
add_action('wp_enqueue_scripts', 'wpdocs_carlifebydani_scripts');


function register_my_menus()
{
    register_nav_menus(
        array(
            'top-menu' => __('Top Menu'),
            'top-tags-menu' => __('Top Tags Menu'),
            'main-menu' => __('Main Menu'),
            'share-menu' => __('Share Menu'),
            'top-10-menu' => __('Top 10'),
            'footer-menu' => __('Footer Menu'),
            'bottom-menu' => __('Bottom Menu'),
        )
    );
}
add_action('init', 'register_my_menus');


/*
 * WordPress: Remove unwonted image sizes.
 * In this code I remove the three sizes medium_large, 1536x1536, 2048x2048
 * See full article: https://bloggerpilot.com/en/disable-wordpress-image-sizes/
 */

add_filter('intermediate_image_sizes', function ($sizes) {
    return array_diff($sizes, ['medium_large']);  // Medium Large (768 x 0)
});

add_action('init', 'j0e_remove_large_image_sizes');
function j0e_remove_large_image_sizes()
{
    remove_image_size('1536x1536');             // 2 x Medium Large (1536 x 1536)
    remove_image_size('2048x2048');             // 2 x Large (2048 x 2048)
}

// Use jquery selectroin glightbox.initjs instead of this
// function glightbox_class($content)
// {
//     // global $post;
//     $pattern = "/<a(.*?)href=('|\")(.*?).(bmp|gif|jpeg|jpg|png)('|\")(.*?)>/i";
//     $replacement = '<a$1 class="glightbox" href=$2$3.$4$5$6>';
//     $content = preg_replace($pattern, $replacement, $content);
//     return $content;
// }
// add_filter('the_content', 'glightbox_class');



/**
 * Expose the `news_csv` post meta (the episode's news-story sheet URL) to the
 * REST API. Plain legacy postmeta otherwise has no REST presence at all.
 * The SEO pipeline (seo-keyphrase-research Phase A) only ever reads this
 * field, but `auth_callback` gates both directions of REST access — a
 * request that instead writes `meta.news_csv` still succeeds for any user
 * who can edit_posts. Not a public field either way: the callback runs for
 * both read and write, so an unauthenticated request sees nothing.
 */
add_action('init', function () {
    register_post_meta('post', 'news_csv', [
        'show_in_rest'  => true,
        'single'        => true,
        'type'          => 'string',
        'auth_callback' => function () {
            return current_user_can('edit_posts');
        },
    ]);
});

function add_tag_links_to_content($content)
{

    if (is_single()) {
        $post_tags = get_the_tags();

        if ($post_tags) {
            while ($tag = array_pop($post_tags)) {      // Reverse loop, when have tags like #Renault #Renault 5, link the extended tag first
                $tag_link = get_tag_link($tag->term_id);
                $tag_link_html = '<a href="' . esc_url($tag_link) . '">' . esc_html($tag->name) . '</a>';
                $content = preg_replace(
                    '/(<((?!a|td|strong|h2|h3|figcaption)[^>]*)>[^<]*?\b)' . preg_quote($tag->name, '/') . '(\b.*?<\/[^>]*>)/iu',
                    '$1' . $tag_link_html . '$3',
                    $content,
                    1 // one link per tag per post, not up to 5 — was flooding thin /tag/ archives with duplicate links
                );
            }
        }
    }

    return $content;
}
add_filter('the_content', 'add_tag_links_to_content');


function add_blank_to_links($content)
{

    if (is_single() || is_page()) {
        $content = preg_replace(
            '/<a\s+href\s*=\s*["\'](https?:\/\/(?!' . preg_quote($_SERVER['SERVER_NAME'], '/') . ')[^"\']+)["\'](?![^>]*\srel=)([^>]*)>/iu',
            '<a href="$1" target="_blank" rel="nofollow"$3>',
            $content
        );
    }

    return $content;
}
add_filter('the_content', 'add_blank_to_links');

/**
 * Returns true when $url is safe to fetch server-side:
 * HTTPS-only, resolves to a public IPv4 (blocks private/reserved ranges and IPv6).
 */
function carlifebydani_is_safe_url( string $url ): bool {
    if ( wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https' ) {
        return false;
    }
    $host = wp_parse_url( $url, PHP_URL_HOST );
    if ( ! $host ) {
        return false;
    }
    $ip = gethostbyname( $host );
    if (
        $ip === $host ||
        filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) === false ||
        filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false
    ) {
        return false;
    }
    return true;
}

add_action('wp_ajax_nopriv_fetch_og_image', 'fetch_og_image_proxy');
add_action('wp_ajax_fetch_og_image',         'fetch_og_image_proxy');

function fetch_og_image_proxy() {
    check_ajax_referer('fetch_og_image_nonce', 'nonce');

    $url    = isset($_GET['url']) ? esc_url_raw(wp_unslash($_GET['url'])) : '';
    $scheme = wp_parse_url($url, PHP_URL_SCHEME);
    $host   = wp_parse_url($url, PHP_URL_HOST);

    // Only HTTPS — blocks file://, php://, gopher://, dict://, http:// etc.
    if ($scheme !== 'https' || !$host) {
        wp_send_json_error('Only HTTPS URLs allowed', 400);
    }

    if ( ! carlifebydani_is_safe_url( $url ) ) {
        wp_send_json_error('Disallowed target', 403);
    }

    // Fetch with wp_remote_get — no cookies, no auth headers.
    // Allow up to 3 redirects (canonical URLs, trailing-slash redirects, etc.).
    // SSRF is checked on the initial URL; standard public-web redirects are safe.
    $response = wp_remote_get($url, [
        'timeout'             => 5,
        'redirection'         => 3,
        'limit_response_size' => 102400,
        'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'cookies'             => [],
    ]);

    if (is_wp_error($response)) {
        wp_send_json_error('Fetch failed', 502);
    }

    $status = wp_remote_retrieve_response_code($response);
    if ($status < 200 || $status >= 300) {
        wp_send_json_error('Upstream error: ' . (int) $status, 502);
    }

    wp_send_json(['contents' => wp_remote_retrieve_body($response)]);
}

//Ninja Forms Custom Background Image
function custom_header_code()
{
    $current_post = get_post();

    if ( ! $current_post || ($current_post->post_type !== 'page' && $current_post->post_type !== 'post') ) {
        return;
    }
    $cover_image = get_post_meta($current_post->ID, 'form-image', true);
    if ($cover_image) {
        echo "<style id='ninja_forms_custom_bg'>.post-content .nf-form-wrap {
            @media (width >= 64rem) { background-image: url('" . esc_url($cover_image) . "');} }
        </style>";
    }
}
add_action('wp_head', 'custom_header_code');
