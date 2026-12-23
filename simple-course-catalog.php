<?php
/**
 * Plugin Name: Simple Course Catalog
 * Description: Publish a course catalog with syllabus, instructor, duration and enrollment links.
 * Version: 1.0.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Carlos Martínez Romero
 * Author URI: https://carlosmr.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: simple-course-catalog
 * Domain Path: /languages
 */

namespace CarlosMR\cmr_course;

defined( 'ABSPATH' ) || exit;

add_action( 'init', static function () {
    // WordPress 6.8+ discovers Domain Path. Older standalone ZIPs need an es_ES fallback.
    if ( version_compare( get_bloginfo( 'version' ), '6.8', '>=' ) || 'es_ES' !== determine_locale() ) return;
    if ( is_textdomain_loaded( 'simple-course-catalog' ) || is_readable( WP_LANG_DIR . '/plugins/simple-course-catalog-es_ES.mo' ) ) return;
    load_textdomain( 'simple-course-catalog', __DIR__ . '/languages/simple-course-catalog-es_ES.mo' );
}, 0 );

const TYPE = 'cmr_course';
const TOPIC = 'cmr_course_topic';

function schema() {
    return array(
        'teacher' => array( __('Instructor', 'simple-course-catalog'), 'text' ),
        'duration' => array( __('Duration', 'simple-course-catalog'), 'text' ),
        'enroll' => array( __('Enroll', 'simple-course-catalog'), 'url' ),
    );
}

function register_content() {
    register_post_type( TYPE, array(
        'labels' => array( 'name' => __('Courses', 'simple-course-catalog'), 'singular_name' => __('Course', 'simple-course-catalog'), 'add_new_item' => __('Course', 'simple-course-catalog') ),
        'public' => true, 'show_ui' => true, 'show_in_rest' => true,
        'has_archive' => false, 'rewrite' => false,
        'menu_icon' => 'dashicons-welcome-learn-more',
        'supports' => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'page-attributes' ),
    ) );
    register_taxonomy( TOPIC, TYPE, array(
        'label' => __('Subjects', 'simple-course-catalog'), 'hierarchical' => true, 'show_admin_column' => true,
        'public' => false, 'show_ui' => true, 'show_in_rest' => true, 'rewrite' => false,
    ) );
}
add_action( 'init', __NAMESPACE__ . '\\register_content' );

add_action( 'add_meta_boxes_cmr_course', static function () {
    add_meta_box( 'cmr-course', __('Details', 'simple-course-catalog'), static function ( $post ) {
        wp_nonce_field( 'cmr_course', 'cmr_course_nonce' );
        foreach ( schema() as $key => list( $label, $kind ) ) {
            $value = get_post_meta( $post->ID, '_cmr_course_' . $key, true );
            echo '<p><label>' . esc_html( $label ) . '<input class="widefat" type="' . esc_attr( $kind ) . '" name="cmr_course[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"></label></p>';
        }
    }, TYPE );
} );

function clean( $value, $kind ) {
    if ( ! is_string( $value ) ) return '';
    if ( 'datetime-local' === $kind ) {
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
        return $date && $date->format( 'Y-m-d\TH:i' ) === $value ? $value : '';
    }
    return sanitize_text_field( $value );
}

add_action( 'save_post_cmr_course', static function ( $id ) {
    if ( wp_is_post_autosave( $id ) || wp_is_post_revision( $id ) || ! current_user_can( 'edit_post', $id ) ) return;
    if ( empty( $_POST['cmr_course_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cmr_course_nonce'] ) ), 'cmr_course' ) ) return;
    foreach ( schema() as $key => list( $label, $kind ) ) {
        if ( ! isset( $_POST['cmr_course'][$key] ) ) continue;
        if ( ! is_string( $_POST['cmr_course'][$key] ) ) continue;
        $value = 'url' === $kind
            ? esc_url_raw( wp_unslash( $_POST['cmr_course'][$key] ), array( 'https', 'http' ) )
            : clean( sanitize_text_field( wp_unslash( $_POST['cmr_course'][$key] ) ), $kind );
        update_post_meta( $id, '_cmr_course_' . $key, wp_slash( $value ) );
    }
} );

function values( $id ) {
    $data = array();
    foreach ( schema() as $key => $field ) $data[$key] = get_post_meta( $id, '_cmr_course_' . $key, true );
    return $data;
}

function details( $id ) {
    $m = values( $id );
    $html = '';
    foreach ( schema() as $key => list( $label, $kind ) ) {
        if ( '' === $m[$key] ) continue;
        if ( 'url' === $kind ) {
            $html .= '<p><a class="wp-element-button" href="' . esc_url( $m[$key] ) . '">' . esc_html( $label ) . '</a></p>';
        } else {
            $html .= '<p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $m[$key] ) . '</p>';
        }
    }
    return $html;
}

add_filter( 'the_content', static function ( $content ) {
    if ( ! is_singular( TYPE ) || ! in_the_loop() || ! is_main_query() || post_password_required() ) return $content;
    return $content . '<div class="cmr-course">' . details( get_the_ID() ) . '</div>';
} );

// Public, read-only filters must also work in bookmarks and cached pages.
add_filter( 'query_vars', static function ( $vars ) {
    $vars[] = 'cmr_course_page';
    return $vars;
} );

function param( $key ) {
    $value = get_query_var( $key, '' );
    return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
}

add_shortcode( 'cmr_courses', static function ( $atts ) {
    static $busy = false;
    if ( $busy ) return '';
    $busy = true;
    $limit = min( 50, max( 1, absint( $atts['limit'] ?? 12 ) ) );
    $page = max( 1, absint( param( 'cmr_course_page' ) ) );
    $topic = sanitize_title( $atts['topic'] ?? '' );
    $args = array(
        'post_type' => TYPE, 'post_status' => 'publish', 'has_password' => false,
        'no_found_rows' => true,
        'orderby' => array( 'menu_order' => 'ASC', 'title' => 'ASC', 'ID' => 'ASC' ),
    );
    $html = '<section class="cmr-course">';

    if ( $topic ) $args['tax_query'] = array( array( 'taxonomy' => TOPIC, 'field' => 'slug', 'terms' => $topic ) );

    // One extra result tells us whether to offer Next without counting every match.
    $args['posts_per_page'] = $limit + 1;
    $args['offset'] = ( $page - 1 ) * $limit;
    $list = new \WP_Query( $args );
    $has_more = count( $list->posts ) > $limit;
    $items = array_slice( $list->posts, 0, $limit );

    if ( ! $items ) $html .= '<p>' . esc_html( __('No results.', 'simple-course-catalog') ) . '</p>';
    foreach ( $items as $item ) {
        $id = $item->ID;
        $title = esc_html( get_the_title( $id ) );
        $html .= '<article style="margin-block:1.5em;padding-block:1em;border-bottom:1px solid currentColor">' . get_the_post_thumbnail( $id, 'medium' )
            . '<h3><a href="' . esc_url( get_permalink( $id ) ) . '">' . $title . '</a></h3>'
            . wpautop( esc_html( get_the_excerpt( $item ) ) ) . details( $id ) . '</article>';
    }
    if ( $page > 1 ) $html .= '<a href="' . esc_url( add_query_arg( 'cmr_course_page', $page - 1 ) ) . '">' . esc_html( __('Previous', 'simple-course-catalog') ) . '</a> ';
    if ( $has_more ) $html .= '<a href="' . esc_url( add_query_arg( 'cmr_course_page', $page + 1 ) ) . '">' . esc_html( __('Next', 'simple-course-catalog') ) . '</a>';
    $busy = false;
    return $html . '</section>';
} );
