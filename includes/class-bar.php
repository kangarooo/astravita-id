<?php
defined( 'ABSPATH' ) || exit;

/**
 * The AstraVita bar: one top menu on every site of the network (main site and
 * member sites), like Facebook's top bar.
 *
 *   [✦ ASTRA VITA] [search]   Home · Activity · Members · Groups · Theatre · …   [+] [chat] [bell] [avatar ▾]
 *
 * Centre links come from the main site's menu in location "AstraVita bar"
 * (Appearance → Menus). Add an icon with a CSS class on the menu item, e.g.
 * "icon-theatre" (icons: see ICONS). Without a menu, links are built from what
 * exists: BuddyPress activity / members / groups and the pages theatre, events,
 * learn, votes and shop. Kids accounts see only the theatre.
 * Network-activated, so member site owners cannot remove it.
 */
final class AVID_Bar {

	/** 24×24 stroke icons. */
	const ICONS = array(
		'home'     => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
		'activity' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
		'members'  => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><circle cx="17" cy="9" r="2.5"/><path d="M17 14c2.4 0 4 1.5 4.5 4"/>',
		'groups'   => '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="12" cy="10" r="3"/><path d="M7 18c.9-2.2 2.8-3.4 5-3.4s4.1 1.2 5 3.4"/>',
		'theatre'  => '<path d="M4 4h16v6a8 8 0 0 1-16 0z"/><path d="M8.5 9h.01M15.5 9h.01"/><path d="M9 13c1.6 1.4 4.4 1.4 6 0"/>',
		'events'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
		'learn'    => '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 2.5 9 2.5 12 0v-5"/>',
		'votes'    => '<path d="M4 11h16v9H4z"/><path d="M8 11l3-7 5 2-2 5"/>',
		'shop'     => '<path d="M4 7h16l-1.5 12h-13z"/><path d="M9 7a3 3 0 0 1 6 0"/>',
		'site'     => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 3 2.5 15 0 18M12 3c-2.5 3-2.5 15 0 18"/>',
		'plus'     => '<path d="M12 5v14M5 12h14"/>',
		'chat'     => '<path d="M4 5h16v11H9l-5 4z"/>',
		'bell'     => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
		'search'   => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
		'star'     => '<path d="M12 2l2.6 6.8L22 9.3l-5.6 4.6L18 21l-6-3.8L6 21l1.6-7.1L2 9.3l7.4-.5z"/>',
	);

	public static function init(): void {
		add_action( 'after_setup_theme', array( __CLASS__, 'register_menu' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'style' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ) );
		// Same bar on wp-login.php (WordPress builds that page without the theme).
		add_action( 'login_head', array( __CLASS__, 'style' ) );
		add_action( 'login_footer', array( __CLASS__, 'render' ), 99 );
	}

	/** Whether the bar is shown on this page; themes hide their own header when it is. */
	public static function active(): bool {
		return self::show();
	}

	public static function register_menu(): void {
		register_nav_menus( array( 'avid_bar' => 'AstraVita bar (top menu on every site)' ) );
	}

	private static function show(): bool {
		return AVID_Settings::get( 'network_bar' ) && ! is_admin() && (bool) apply_filters( 'avid_show_network_bar', true );
	}

	private static function main_id(): int {
		return is_multisite() ? get_main_site_id() : get_current_blog_id();
	}

	private static function main_url( string $path = '/' ): string {
		return get_home_url( self::main_id(), $path );
	}

	public static function icon( string $name ): string {
		$paths = self::ICONS[ $name ] ?? self::ICONS['star'];
		return '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
	}

	/** @return list<array{label:string,url:string,icon:string}> */
	public static function items(): array {
		if ( AVID_Kids::is_kid() ) {
			return array( array( 'label' => 'Theatre', 'url' => AVID_Kids::theatre_url(), 'icon' => 'theatre' ) );
		}
		$switched = is_multisite() && ! is_main_site();
		if ( $switched ) {
			switch_to_blog( self::main_id() );
		}
		$items     = array();
		$locations = get_nav_menu_locations();
		if ( ! empty( $locations['avid_bar'] ) ) {
			foreach ( (array) wp_get_nav_menu_items( $locations['avid_bar'] ) as $item ) {
				if ( (int) $item->menu_item_parent ) {
					continue;
				}
				$icon = 'star';
				foreach ( (array) $item->classes as $class ) {
					if ( str_starts_with( (string) $class, 'icon-' ) ) {
						$icon = substr( $class, 5 );
					}
				}
				$items[] = array( 'label' => $item->title, 'url' => $item->url, 'icon' => $icon );
			}
		} else {
			$items[] = array( 'label' => 'Home', 'url' => home_url( '/' ), 'icon' => 'home' );
			if ( function_exists( 'bp_is_active' ) ) {
				if ( bp_is_active( 'activity' ) && function_exists( 'bp_get_activity_directory_permalink' ) ) {
					$items[] = array( 'label' => 'Activity', 'url' => bp_get_activity_directory_permalink(), 'icon' => 'activity' );
				}
				if ( function_exists( 'bp_get_members_directory_permalink' ) ) {
					$items[] = array( 'label' => 'Members', 'url' => bp_get_members_directory_permalink(), 'icon' => 'members' );
				}
				if ( bp_is_active( 'groups' ) && function_exists( 'bp_get_groups_directory_permalink' ) ) {
					$items[] = array( 'label' => 'Groups', 'url' => bp_get_groups_directory_permalink(), 'icon' => 'groups' );
				}
			}
			$pages = array(
				trim( (string) AVID_Settings::get( 'kids_theatre_path' ), '/' ) => array( 'Theatre', 'theatre' ),
				'events' => array( 'Events', 'events' ),
				'learn'  => array( 'Learn', 'learn' ),
				'votes'  => array( 'Votes', 'votes' ),
				'shop'   => array( 'Shop', 'shop' ),
			);
			foreach ( $pages as $slug => $info ) {
				$page = $slug ? get_page_by_path( $slug ) : null;
				if ( $page && 'publish' === $page->post_status ) {
					$items[] = array( 'label' => $info[0], 'url' => get_permalink( $page ), 'icon' => $info[1] );
				}
			}
		}
		if ( $switched ) {
			restore_current_blog();
		}
		return (array) apply_filters( 'avid_bar_items', $items );
	}

	private static function profile_url( int $user_id ): string {
		if ( function_exists( 'bp_members_get_user_url' ) ) {
			return bp_members_get_user_url( $user_id );
		}
		if ( function_exists( 'bp_core_get_user_domain' ) ) {
			return bp_core_get_user_domain( $user_id );
		}
		return get_admin_url( self::main_id(), 'profile.php' );
	}

	private static function badge( int $count ): string {
		return $count > 0 ? '<span class="avid-badge">' . ( $count > 99 ? '99+' : (int) $count ) . '</span>' : '';
	}

	private static function current_url(): string {
		$host = (string) ( $_SERVER['HTTP_HOST'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return set_url_scheme( '//' . $host . $uri );
	}

	public static function style(): void {
		if ( ! self::show() ) {
			return;
		}
		$top = is_admin_bar_showing() ? 32 : 0;
		?>
<style id="avid-bar-css">
html{margin-top:<?php echo (int) $top + 56; ?>px!important}
#avid-bar{position:fixed;top:<?php echo (int) $top; ?>px;left:0;right:0;height:56px;z-index:99998;display:flex;align-items:center;gap:8px;padding:0 12px;box-sizing:border-box;background:#0b1530;color:#e8ecf7;font:500 14px/1 system-ui,-apple-system,"Segoe UI",sans-serif;box-shadow:0 1px 0 rgba(243,210,122,.25),0 2px 8px rgba(0,0,0,.35)}
#avid-bar *{box-sizing:border-box}
#avid-bar a{color:inherit;text-decoration:none}
#avid-bar .avid-left,#avid-bar .avid-right{display:flex;align-items:center;gap:8px;flex:1 1 0;min-width:0}
#avid-bar .avid-right{justify-content:flex-end}
#avid-bar .avid-brand{display:flex;align-items:center;gap:6px;color:#f3d27a;font-weight:800;letter-spacing:.1em;white-space:nowrap}
#avid-bar .avid-brand svg{fill:#c8102e;stroke:#f3d27a}
#avid-bar .avid-search{display:flex;align-items:center;gap:6px;background:rgba(255,255,255,.08);border-radius:20px;padding:0 12px;height:38px;max-width:240px;flex:1}
#avid-bar .avid-search input{background:none;border:0;color:#e8ecf7;outline:0;width:100%;font:inherit}
#avid-bar .avid-nav{display:flex;align-items:stretch;height:56px;gap:2px;flex:0 1 auto;overflow-x:auto;scrollbar-width:none}
#avid-bar .avid-nav a{display:flex;align-items:center;gap:6px;padding:0 14px;border-bottom:3px solid transparent;color:#b9c2da}
#avid-bar .avid-nav a:hover{background:rgba(255,255,255,.06);color:#fff}
#avid-bar .avid-nav a.is-active{color:#f3d27a;border-bottom-color:#f3d27a}
#avid-bar .avid-round{position:relative;display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.1);border:0;color:#e8ecf7;cursor:pointer;padding:0}
#avid-bar .avid-round:hover{background:rgba(255,255,255,.18)}
#avid-bar .avid-badge{position:absolute;top:-4px;right:-4px;min-width:19px;height:19px;padding:0 5px;border-radius:10px;background:#c8102e;color:#fff;font-size:12px;line-height:19px;text-align:center}
#avid-bar details{position:relative}
#avid-bar summary{list-style:none}
#avid-bar summary::-webkit-details-marker{display:none}
#avid-bar summary img{width:40px;height:40px;border-radius:50%;display:block}
#avid-bar .avid-menu{position:absolute;right:0;top:48px;min-width:230px;background:#131f42;border:1px solid rgba(243,210,122,.25);border-radius:10px;padding:8px;box-shadow:0 8px 24px rgba(0,0,0,.45)}
#avid-bar .avid-menu a,#avid-bar .avid-menu button{display:flex;align-items:center;gap:10px;width:100%;padding:10px;border-radius:8px;background:none;border:0;color:#e8ecf7;font:inherit;cursor:pointer;text-align:left}
#avid-bar .avid-menu a:hover,#avid-bar .avid-menu button:hover{background:rgba(255,255,255,.08)}
#avid-bar .avid-menu form{margin:0}
#avid-bar .avid-btn{padding:9px 14px;border-radius:8px;background:#f3d27a;color:#0b1530;font-weight:700}
#avid-bar .avid-btn-ghost{padding:9px 14px;color:#f3d27a}
@media (max-width:1100px){#avid-bar .avid-nav span{display:none}}
@media (max-width:782px){html{margin-top:<?php echo ( $top ? 46 : 0 ) + 56; ?>px!important}#avid-bar{top:<?php echo $top ? 46 : 0; ?>px}#avid-bar .avid-search{display:none}#avid-bar .avid-brand b{display:none}#avid-bar .avid-nav a{padding:0 10px}}
</style>
		<?php
	}

	public static function render(): void {
		if ( ! self::show() ) {
			return;
		}
		$current = self::current_url();
		$kid     = AVID_Kids::is_kid();
		$nav     = '';
		foreach ( self::items() as $i => $item ) {
			$url    = (string) $item['url'];
			$active = 0 === $i && ! $kid ? untrailingslashit( $current ) === untrailingslashit( $url ) : str_starts_with( $current, $url );
			$nav   .= sprintf(
				'<a href="%s" title="%s" class="%s">%s<span>%s</span></a>',
				esc_url( $url ),
				esc_attr( $item['label'] ),
				$active ? 'is-active' : '',
				self::icon( (string) $item['icon'] ),
				esc_html( $item['label'] )
			);
		}

		echo '<nav id="avid-bar" aria-label="AstraVita">';
		echo '<div class="avid-left">';
		printf( '<a class="avid-brand" href="%s">%s<b>ASTRA VITA</b></a>', esc_url( $kid ? AVID_Kids::theatre_url() : self::main_url() ), self::icon( 'star' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG.
		if ( ! $kid ) {
			printf(
				'<form class="avid-search" role="search" method="get" action="%s">%s<input type="search" name="s" placeholder="%s" aria-label="%s"></form>',
				esc_url( self::main_url() ),
				self::icon( 'search' ), // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG.
				esc_attr( 'Search AstraVita' ),
				esc_attr( 'Search AstraVita' )
			);
		}
		echo '</div>';
		echo '<div class="avid-nav">' . $nav . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		echo '<div class="avid-right">';
		self::render_right( $kid );
		echo '</div></nav>';
	}

	private static function render_right( bool $kid ): void {
		if ( ! is_user_logged_in() ) {
			printf(
				'<a class="avid-btn-ghost" href="%s">%s</a><a class="avid-btn" href="%s">%s</a>',
				esc_url( get_site_url( self::main_id(), 'wp-login.php', 'login' ) ),
				esc_html( 'Log in' ),
				esc_url( is_multisite() ? network_site_url( 'wp-signup.php' ) : wp_registration_url() ),
				esc_html( 'Join' )
			);
			return;
		}
		$user_id = get_current_user_id();
		$profile = self::profile_url( $user_id );

		if ( ! $kid ) {
			// [+] Create: own site, or a link to it.
			if ( is_multisite() ) {
				$own = AVID_Multisite::own_site_id( $user_id );
				if ( $own ) {
					printf( '<a class="avid-round" href="%s" title="%s">%s</a>', esc_url( get_home_url( $own, '/' ) ), esc_attr( 'My site' ), self::icon( 'site' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				} elseif ( AVID_Multisite::may_create_site( $user_id ) ) {
					echo '<details class="avid-create"><summary class="avid-round" title="Create">' . self::icon( 'plus' ) . '</summary><div class="avid-menu">' . AVID_Multisite::create_site_form() . '</div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in create_site_form().
				}
			}
			if ( function_exists( 'bp_is_active' ) && bp_is_active( 'messages' ) && function_exists( 'messages_get_unread_count' ) ) {
				printf( '<a class="avid-round" href="%s" title="%s">%s%s</a>', esc_url( trailingslashit( $profile ) . 'messages/' ), esc_attr( 'Messages' ), self::icon( 'chat' ), self::badge( (int) messages_get_unread_count( $user_id ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			if ( function_exists( 'bp_is_active' ) && bp_is_active( 'notifications' ) && function_exists( 'bp_notifications_get_unread_notification_count' ) ) {
				printf( '<a class="avid-round" href="%s" title="%s">%s%s</a>', esc_url( trailingslashit( $profile ) . 'notifications/' ), esc_attr( 'Notifications' ), self::icon( 'bell' ), self::badge( (int) bp_notifications_get_unread_notification_count( $user_id ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}

		$user  = wp_get_current_user();
		$links = array();
		if ( ! $kid ) {
			$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $profile ), esc_html( $user->display_name ) );
			$links[] = sprintf( '<a href="%s">%s</a>', esc_url( get_admin_url( self::main_id(), 'profile.php' ) ), esc_html( 'Settings & Smart-ID' ) );
		}
		$links[] = sprintf( '<a href="%s">%s</a>', esc_url( wp_logout_url( self::main_url() ) ), esc_html( 'Log out' ) );
		printf(
			'<details class="avid-account"><summary title="%s">%s</summary><div class="avid-menu">%s</div></details>',
			esc_attr( $user->display_name ),
			get_avatar( $user_id, 40, '', '' ),
			implode( '', $links ) // Escaped above.
		);
	}
}
