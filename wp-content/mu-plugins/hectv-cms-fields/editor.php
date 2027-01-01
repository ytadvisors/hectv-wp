<?php
/**
 * Editor compatibility for pages that use legacy interactive ACF controls.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Production Home page ID (matches the Required Posts ACF location rule). */
define( 'HECTV_HOME_PAGE_ID', 31155 );

/**
 * Keep ACF 5.6.9's private hook registry alive beside WordPress's modern one.
 *
 * ACF 5.6.9 assigns its legacy event manager to window.wp.hooks. Modern
 * WordPress later restores the core hook package, which strands every ACF
 * ready/append callback registered in the legacy manager. The visible result
 * is a block-editor metabox whose repeater rows can be added but whose
 * post-object Select2 controls never initialize.
 *
 * Loading core's wp-hooks first lets us capture both registries around the ACF
 * script. ACF continues to use its private registry while WordPress retains its
 * own global registry. Scope this bridge to post edit/new screens (post.php and post-new.php) so
 * WordPress 6.6+/7.x core hooks (including applyFiltersAsync) are never
 * clobbered by legacy ACF 5.6.9 while unrelated admin screens stay untouched.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function hectv_cms_bridge_legacy_acf_hooks( $hook_suffix ) {
	if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}

	$scripts = wp_scripts();
	if ( empty( $scripts->registered['acf-input'] ) ) {
		return;
	}

	$acf_input = $scripts->registered['acf-input'];
	if ( ! in_array( 'wp-hooks', $acf_input->deps, true ) ) {
		$acf_input->deps[] = 'wp-hooks';
	}

	wp_add_inline_script(
		'acf-input',
		'window.hectvAcfCoreHooks = window.wp && window.wp.hooks ? window.wp.hooks : null;',
		'before'
	);

	wp_add_inline_script(
		'acf-input',
		<<<'JS'
(function (window) {
	'use strict';

	var acf = window.acf;
	var legacyHooks = window.wp && window.wp.hooks;
	var coreHooks = window.hectvAcfCoreHooks;

	if (!acf || !legacyHooks || typeof legacyHooks.storage !== 'function') {
		if (coreHooks && window.wp) {
			window.wp.hooks = coreHooks;
		}
		return;
	}

	function callLegacy(method, argsLike, splitNames) {
		var args = Array.prototype.slice.call(argsLike);
		var names = splitNames ? String(args[0] || '').split(' ') : [String(args[0] || '')];
		var result;

		for (var i = 0; i < names.length; i++) {
			if (!names[i]) {
				continue;
			}
			var callArgs = args.slice();
			callArgs[0] = 'acf/' + names[i];
			result = legacyHooks[method].apply(legacyHooks, callArgs);
		}

		return result;
	}

	acf.add_action = function () {
		callLegacy('addAction', arguments, true);
		return acf;
	};
	acf.remove_action = function () {
		callLegacy('removeAction', arguments, false);
		return acf;
	};
	acf.do_action = function () {
		callLegacy('doAction', arguments, false);
		return acf;
	};
	acf.add_filter = function () {
		callLegacy('addFilter', arguments, false);
		return acf;
	};
	acf.remove_filter = function () {
		callLegacy('removeFilter', arguments, false);
		return acf;
	};
	acf.apply_filters = function () {
		return callLegacy('applyFilters', arguments, false);
	};

	if (coreHooks && window.wp) {
		window.wp.hooks = coreHooks;
	}
	try {
		delete window.hectvAcfCoreHooks;
	} catch (error) {
		window.hectvAcfCoreHooks = null;
	}
}(window));
JS,
		'after'
	);
}

add_action( 'admin_enqueue_scripts', 'hectv_cms_bridge_legacy_acf_hooks', 100 );
/**
 * Default the Gutenberg split-view Meta Boxes drawer to open on post editors.
 *
 * WordPress 6.7+/7.x collapses the bottom Meta Boxes pane by default, which
 * hides Post Details and Event Details behind a thin footer bar until toggled.
 * Using core/preferences setDefaults() opens the pane at a balanced split
 * height only when the user has not saved their own preference.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function hectv_cms_default_open_metabox_drawer( $hook_suffix ) {
	if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}

	$scripts = wp_scripts();
	if ( empty( $scripts->registered['wp-edit-post'] ) ) {
		return;
	}

	wp_add_inline_script(
		'wp-edit-post',
		<<<'JS'
(function (window) {
	'use strict';
	var wp = window.wp;
	if (!wp || !wp.domReady || !wp.data) {
		return;
	}
	wp.domReady(function () {
		var dispatch = wp.data.dispatch && wp.data.dispatch('core/preferences');
		if (!dispatch || typeof dispatch.setDefaults !== 'function') {
			return;
		}
		dispatch.setDefaults('core/edit-post', {
			metaBoxesMainIsOpen: true,
			metaBoxesMainOpenHeight: 420
		});
	});
}(window));
JS,
		'after'
	);
}

add_action( 'admin_enqueue_scripts', 'hectv_cms_default_open_metabox_drawer', 110 );
