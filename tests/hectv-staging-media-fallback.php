<?php
/**
 * Focused contracts for the staging-only cloned-media fallback.
 * Run: php tests/hectv-staging-media-fallback.php
 */

define( 'ABSPATH', __DIR__ );
putenv( 'HECTV_ENVIRONMENT=staging' );

$filters             = array();
$attachment_files    = array();
$test_upload_basedir = '/definitely-missing-hectv-staging-uploads';

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $filters;
	$filters[ $hook ][ $priority ][] = array(
		'callback'      => $callback,
		'accepted_args' => $accepted_args,
	);
}

function get_post_meta( $post_id, $key, $single = true ) {
	global $attachment_files;
	if ( $key !== '_wp_attached_file' ) {
		return '';
	}
	return isset( $attachment_files[ $post_id ] ) ? $attachment_files[ $post_id ] : '';
}

function wp_get_upload_dir() {
	global $test_upload_basedir;
	return array( 'basedir' => $test_upload_basedir );
}

function expect_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		fwrite( STDERR, "$message\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
		exit( 1 );
	}
}

function expect_true( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "$message\n" );
		exit( 1 );
	}
}

require dirname( __DIR__ ) . '/wp-content/mu-plugins/hectv-staging-media-fallback.php';

expect_true( isset( $filters['wp_get_attachment_url'][20][0] ), 'Attachment URL filter should register in staging.' );
$callback = $filters['wp_get_attachment_url'][20][0]['callback'];
expect_same( 2, $filters['wp_get_attachment_url'][20][0]['accepted_args'], 'Attachment URL filter must receive the attachment ID.' );
expect_true( isset( $filters['wp_get_attachment_image_src'][120][0] ), 'Image source filter should run after media-plugin filters.' );
$image_callback = $filters['wp_get_attachment_image_src'][120][0]['callback'];
expect_same( 4, $filters['wp_get_attachment_image_src'][120][0]['accepted_args'], 'Image source filter must receive the full WordPress image context.' );

$original_url        = 'https://staging-wp.hectv.org/wp-content/uploads/2026/07/example.jpg';
$attachment_files[1] = '2026/07/Sweeney Todd #1.jpg';
expect_same(
	'https://prd-hectv-wp-media.s3.us-east-2.amazonaws.com/wp-content/uploads/2026/07/Sweeney%20Todd%20%231.jpg',
	$callback( $original_url, 1 ),
	'Missing cloned media should use the encoded public production-media URL.'
);
expect_same(
	array( 'https://prd-hectv-wp-media.s3.us-east-2.amazonaws.com/wp-content/uploads/2026/07/Sweeney%20Todd%20%231-300x169.jpg', 300, 169, true ),
	$image_callback(
		array( 'https://staging-wp.hectv.org/wp-content/uploads/2026/07/Sweeney%20Todd%20%231-300x169.jpg', 300, 169, true ),
		1,
		'medium',
		false
	),
	'ACF image previews should preserve their requested thumbnail filename on the fallback host.'
);

$offloaded_url = 'https://s3-us-east-2.amazonaws.com/prd-hectv-wp-media/wp-content/uploads/2026/08/11055800/The-Worlds-Fair.jpg';
$attachment_files[5] = '2026/08/The-Worlds-Fair.jpg';
expect_same(
	$offloaded_url,
	$callback( $offloaded_url, 5 ),
	'Staging must preserve production-media URLs whose offload object key contains an extra prefix.'
);
expect_same(
	array( $offloaded_url, 1920, 1080, false ),
	$image_callback( array( $offloaded_url, 1920, 1080, false ), 5, 'full', false ),
	'Staging image sources must preserve a valid offload-plugin URL.'
);

$offload_subdomain_url = 'https://prd-hectv-wp-media.s3-us-east-2.amazonaws.com/wp-content/uploads/2026/08/11055800/The-Worlds-Fair.jpg';
expect_same(
	$offload_subdomain_url,
	$callback( $offload_subdomain_url, 5 ),
	'Staging must preserve WP Offload Media regional subdomain URLs.'
);
expect_same(
	array( $offload_subdomain_url, 1920, 1080, false ),
	$image_callback( array( $offload_subdomain_url, 1920, 1080, false ), 5, 'full', false ),
	'Staging image sources must preserve WP Offload Media regional subdomain URLs.'
);

$untrusted_bucket_url = 'https://other-bucket.s3-us-east-2.amazonaws.com/wp-content/uploads/2026/08/11055800/The-Worlds-Fair.jpg';
expect_same( false, hectv_staging_media_is_public_url( $untrusted_bucket_url ), 'Staging must reject S3 URLs outside the approved media bucket.' );
expect_same(
	'https://prd-hectv-wp-media.s3.us-east-2.amazonaws.com/wp-content/uploads/2026/08/The-Worlds-Fair.jpg',
	$callback( $untrusted_bucket_url, 5 ),
	'Staging must not preserve an untrusted S3 bucket URL.'
);

$test_upload_basedir = '/';
$attachment_files[2] = 'etc/hosts';
expect_same( $original_url, $callback( $original_url, 2 ), 'Existing staging files must keep their staging URL.' );
expect_same(
	array( $original_url, 768, 432, false ),
	$image_callback( array( $original_url, 768, 432, false ), 2, 'full', false ),
	'Existing staging image previews must keep their staging URL.'
);

$test_upload_basedir = '/definitely-missing-hectv-staging-uploads';
$attachment_files[3] = '../etc/passwd';
expect_same( $original_url, $callback( $original_url, 3 ), 'Unsafe relative paths must not be rewritten.' );

$attachment_files[4] = '';
expect_same( $original_url, $callback( $original_url, 4 ), 'Attachments without a file path must remain unchanged.' );
expect_same( false, $image_callback( false, 4, 'thumbnail', false ), 'Missing image source data must remain unchanged.' );

$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/mu-plugins/hectv-staging-media-fallback.php' );
expect_true( strpos( $source, "array( 'staging', 'production' )" ) !== false, 'Media origin must be limited to staging and production.' );
expect_true( strpos( $source, 'is_file( $local_path )' ) !== false, 'Local staging media must take precedence.' );
expect_true( strpos( $source, 'prd-hectv-wp-media.s3.us-east-2.amazonaws.com' ) !== false, 'Fallback must use the public media bucket.' );


$slashed_input = addslashes(
	'<!-- wp:image {"id":42,"sizeSlug":"large","linkDestination":"none"} -->' .
	'<figure class="wp-block-image size-large"><img src="https://prod-wp.hectv.org/wp-content/uploads/2025/07/example.jpg" alt="" class="wp-image-42" width="1024" height="576" srcset="https://prod-wp.hectv.org/wp-content/uploads/2025/07/example.jpg 1024w" sizes="(max-width: 1024px) 100vw, 1024px"/></figure>' .
	'<!-- /wp:image -->'
);
$slashed_out = stripslashes( hectv_public_media_prepare_editor_content_slashed( $slashed_input ) );
if ( strpos( $slashed_out, 'srcset=' ) !== false || strpos( $slashed_out, 'prod-wp.hectv.org' ) !== false ) {
	fwrite( STDERR, "FAIL: slashed content_save_pre did not clean rendered attributes or legacy origin: $slashed_out\n" );
	exit( 1 );
}
if ( strpos( $slashed_out, 'wp-image-42' ) === false ) {
	fwrite( STDERR, "FAIL: slashed content_save_pre dropped wp-image-42 class\n" );
	exit( 1 );
}

echo "HEC staging media fallback contracts passed.\n";
