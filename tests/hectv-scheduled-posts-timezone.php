<?php
declare(strict_types=1);

$hectv = file_get_contents(__DIR__ . "/../wp-content/mu-plugins/hectv.php");
if ($hectv === false) {
    fwrite(STDERR, "FAIL: unable to read hectv.php\n");
    exit(1);
}
if (preg_match('/^\s*date_default_timezone_set\s*\(/m', $hectv) === 1) {
    fwrite(STDERR, "FAIL: hectv.php must not call date_default_timezone_set() (breaks WP UTC clock & scheduled posts)\n");
    exit(1);
}

$live = file_get_contents(__DIR__ . "/../wp-content/mu-plugins/hectv/classes/hectv_live_videos.php");
if ($live === false || strpos($live, 'current_time("mysql")') === false) {
    fwrite(STDERR, "FAIL: hectv_live_videos.php must use current_time(\"mysql\") instead of PHP date()\n");
    exit(1);
}

echo "HEC scheduled-posts timezone contracts passed.\n";
