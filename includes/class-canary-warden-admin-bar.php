<?php
/**
 * The site's status in the admin bar, for administrators, on the
 * dashboard and on the site: the mark (or a white-labeled workspace's
 * name), a colored dot and a word, and a menu with where it comes from,
 * the checks that have a problem and a link to Canary Warden. Read from
 * the dashboard box's saved copy (Canary_Warden_Dashboard), so it never
 * calls Canary Warden; shown only when Canary Warden asks for it
 * (`admin_bar` in the box) and the administrators haven't turned it off on
 * the settings page. Nothing shows until the site is connected.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Admin_Bar {

	const NODE = 'canary-warden';

	/** Most checks listed in the menu; the rest are counted. */
	const MAX_LISTED = 8;

	public static function boot() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'add' ), 100 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	/**
	 * The menu's few styles, added to WordPress's own admin bar styles
	 * (so they load only where the bar shows).
	 */
	public static function styles() {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_inline_style(
			'admin-bar',
			'#wpadminbar #wp-admin-bar-canary-warden > .ab-item{display:flex;align-items:center}'
			. '#wpadminbar .cw-ab-mark{width:20px;height:20px;margin-right:6px}'
			. '#wpadminbar .cw-ab-dot{display:inline-block;flex:none;width:8px;height:8px;border-radius:50%;margin-right:6px}'
			. '#wpadminbar #wp-admin-bar-canary-warden .ab-submenu{min-width:280px}'
			. '#wpadminbar #wp-admin-bar-canary-warden-source .ab-item{height:auto;padding-top:6px;padding-bottom:8px;margin-bottom:4px;border-bottom:1px solid rgba(240,246,252,.12);line-height:1.5}'
			. '#wpadminbar .cw-ab-heading{display:block;color:#fff;font-weight:600}'
			. '#wpadminbar .cw-ab-sub{display:block;color:#a7aaad;font-size:12px}'
			. '#wpadminbar .cw-ab-row{display:flex;align-items:center;gap:0;width:100%}'
			. '#wpadminbar .cw-ab-name{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#f0f0f1}'
			. '#wpadminbar .cw-ab-type{color:#a7aaad;margin-left:4px}'
			. '#wpadminbar .cw-ab-status{margin-left:16px;color:#c3c4c7;font-size:12px}'
			. '#wpadminbar .cw-ab-more{color:#a7aaad;font-size:12px}'
			. '#wpadminbar .cw-ab-link{color:#72aee6;font-weight:500}'
			. '#wpadminbar li:hover .cw-ab-link,#wpadminbar .cw-ab-link:focus{color:#fff}'
		);
	}

	/**
	 * @param WP_Admin_Bar $bar The admin bar.
	 */
	public static function add( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( null === Canary_Warden_Connection::get() || ! Canary_Warden_Admin::shows( 'admin_bar' ) ) {
			return;
		}

		$state = Canary_Warden_Dashboard::bar();

		if ( null === $state ) {
			return;
		}

		$ours   = 'Canary Warden' === $state['brand'];
		$target = null !== $state['link'] ? array(
			'target' => '_blank',
			'rel'    => 'noopener noreferrer',
		) : array();

		$bar->add_node(
			array(
				'id'    => self::NODE,
				// Our mark, or a white-labeled workspace's own name: never a bare "Problem".
				'title' => ( $ours ? self::mark() : '<span class="ab-label" style="margin-right:6px;">' . esc_html( $state['brand'] ) . '</span>' )
					. self::dot( $state['status'] ) . '<span class="ab-label">' . esc_html( $state['label'] ) . '</span>',
				'href'  => null !== $state['link'] ? $state['link'] : admin_url(),
				'meta'  => $target,
			)
		);

		$heading = '' !== $state['project']
			/* translators: 1: "Canary Warden" or the agency's brand, 2: project name */
			? sprintf( __( '%1$s · %2$s', 'canary-warden' ), $state['brand'], $state['project'] )
			: $state['brand'];

		$bar->add_node(
			array(
				'parent' => self::NODE,
				'id'     => self::NODE . '-source',
				'title'  => '<span class="cw-ab-heading">' . esc_html( $heading ) . '</span>'
					. '<span class="cw-ab-sub">' . esc_html( $state['stale'] ? __( 'Not updated lately: Canary Warden may not reach this site', 'canary-warden' ) : $state['updated'] ) . '</span>',
			)
		);

		foreach ( array_slice( $state['problems'], 0, self::MAX_LISTED ) as $index => $problem ) {
			// "wordpress.test" alone doesn't say which check it is.
			$type = '' !== $problem['type'] && false === stripos( $problem['name'], $problem['type'] ) ? $problem['type'] : '';

			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-check-' . $index,
					'title'  => '<span class="cw-ab-row">'
						. self::dot( $problem['status'] )
						. '<span class="cw-ab-name">' . esc_html( $problem['name'] ) . ( '' !== $type ? '<span class="cw-ab-type">' . esc_html( $type ) . '</span>' : '' ) . '</span>'
						. '<span class="cw-ab-status">' . esc_html( $problem['label'] ) . '</span>'
						. '</span>',
				)
			);
		}

		$more = count( $state['problems'] ) - self::MAX_LISTED;

		if ( $more > 0 ) {
			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-more',
					/* translators: %d: number of other checks with a problem */
					'title'  => '<span class="cw-ab-more">' . esc_html( sprintf( _n( 'and %d more', 'and %d more', $more, 'canary-warden' ), $more ) ) . '</span>',
				)
			);
		}

		if ( array() === $state['problems'] && ! $state['stale'] ) {
			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-fine',
					'title'  => '<span class="cw-ab-row">' . self::dot( 'up' ) . '<span class="cw-ab-name">' . esc_html__( 'Every check is fine', 'canary-warden' ) . '</span></span>',
				)
			);
		}

		// WordPress's own secondary section: a darker footer for the action.
		$bar->add_group(
			array(
				'parent' => self::NODE,
				'id'     => self::NODE . '-actions',
				'meta'   => array( 'class' => 'ab-sub-secondary' ),
			)
		);

		$bar->add_node(
			array(
				'parent' => self::NODE . '-actions',
				'id'     => self::NODE . '-open',
				'title'  => '<span class="cw-ab-link">'
					. ( null !== $state['link']
						/* translators: %s: "Canary Warden" or the agency's brand */
						? esc_html( sprintf( __( 'Open in %s', 'canary-warden' ), $state['brand'] ) ) . ' <span aria-hidden="true">↗</span>'
						: esc_html__( 'See the status box on the dashboard', 'canary-warden' ) )
					. '</span>',
				'href'   => null !== $state['link'] ? $state['link'] : admin_url(),
				'meta'   => $target,
			)
		);
	}

	/**
	 * The mark, sized for the admin bar (bird in its colors, heartbeat in the bar's text color).
	 *
	 * @return string
	 */
	private static function mark() {
		$svg = wp_kses( Canary_Warden_Admin::mark_svg( 'cw-ab-mark' ), Canary_Warden_Admin::svg_tags() );

		return '' !== $svg ? $svg . '<span class="screen-reader-text">Canary Warden</span>' : '<span class="ab-label" style="margin-right:6px;">Canary Warden</span>';
	}

	/**
	 * @param string $status A status code.
	 * @return string
	 */
	private static function dot( $status ) {
		return '<span class="cw-ab-dot" aria-hidden="true" style="background:' . esc_attr( Canary_Warden_Dashboard::color( $status ) ) . ';"></span>';
	}
}
