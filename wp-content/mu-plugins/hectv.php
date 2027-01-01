<?php
/*
 * Plugin Name: HECTV Admin
 * Author: YT Advisors
 * Description: Main Site setup for HEC-TV
 * Text Domain: hectv
 * Version: 0.7
 * Author URI: ytadvisors.com
 * License: GPLv2
*/

// Keep PHP default timezone at UTC as required by WordPress core so scheduled posts (post_date_gmt / wp-cron) fire on time.

//if($_SERVER['WP_DEBUG'] == 1)
//    Inpsyde\Wonolog\bootstrap();

$admin = new \HECTV\HECTV_Admin();