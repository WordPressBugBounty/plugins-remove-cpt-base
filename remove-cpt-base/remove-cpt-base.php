<?php
/*
	Plugin Name:	Remove CPT base
	Plugin URI:		https://www.paypal.me/jakubnovaksl
	Description:	Remove custom post type base slug from url
	Version:		6.8
	Requires at least: 4.7
	Requires PHP:	5.6
	Author:			KubiQ
	Author URI:		https://kubiq.sk
	License:		GPLv2 or later
	License URI:	http://www.gnu.org/licenses/gpl-2.0.html
	Text Domain:	remove-cpt-base
	Domain Path:	/languages
*/

defined( 'ABSPATH' ) || exit;

class remove_cpt_base{

	var $page_slug = 'remove-cpt-base.php';
	var $rcptb_selected, $rcptb_selected_keys;

	static $instance = null;

	static public function init(){
		if( self::$instance == null ){
			self::$instance = new self();
		}
		return self::$instance;
	}

	function __construct(){
		// load user settings from database
		$this->rcptb_selected = get_option( 'rcptb_selected', array() );
		if( ! is_array( $this->rcptb_selected ) ){
			$this->rcptb_selected = array();
		}
		$this->rcptb_selected_keys = array_keys( $this->rcptb_selected );
		
		// render menu item
		add_action( 'admin_menu', function(){
			add_submenu_page(
				'options-general.php',
				__( 'Remove CPT base', 'remove-cpt-base' ),
				__( 'Remove CPT base', 'remove-cpt-base' ),
				'manage_options',
				$this->page_slug,
				array( $this, 'admin_options_page' )
			);
		});
		
		// render Settings link in plugins listing
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function( $links ){
			array_unshift( $links, '<a href="options-general.php?page=' . $this->page_slug . '">' . esc_html__( 'Settings', 'remove-cpt-base' ) . '</a>' );
			return $links;
		});

		// nothing selected, nothing to do
		if( ! $this->rcptb_selected ) return;
		
		// remove CPT base slug from URLs
		add_filter( 'post_type_link', array( $this, 'remove_slug' ), 10, 3 );
		
		// auto redirect old URLs to non-base versions
		add_action( 'template_redirect', array( $this, 'redirect_old_url' ), 1 );

		// here the magic was born
		add_filter( 'request', array( $this, 'fix_request' ) );

		// warn about posts with the same URL
		add_action( 'admin_notices', array( $this, 'classic_editor_notice' ) );
		add_action( 'rest_api_init', array( $this, 'register_conflict_field' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'block_editor_notice' ) );
	}

	// find another published post with the same URL
	function get_conflict( $post ){
		$post = get_post( $post );
		if( ! $post || ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) return null;

		$is_cpt = isset( $this->rcptb_selected[ $post->post_type ] );
		if( ! $is_cpt && ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) return null;

		$post_types = $is_cpt ? array_merge( array( 'post', 'page' ), $this->rcptb_selected_keys ) : $this->rcptb_selected_keys;
		$path = get_page_uri( $post );
		$url = strtolower( untrailingslashit( get_permalink( $post ) ) );
		foreach( $post_types as $post_type ){
			if( $post_type == $post->post_type ) continue;

			$other = get_page_by_path( $path, OBJECT, array( $post_type ) );
			if( ! ( $other instanceof WP_Post ) || ! in_array( $other->post_status, array( 'publish', 'private' ), true ) ) continue;
			// the same slug can be used e.g. in a different language
			if( strtolower( untrailingslashit( get_permalink( $other ) ) ) !== $url ) continue;

			$type = get_post_type_object( $other->post_type );
			// posts and pages have priority, then the older one
			$is_hidden = $is_cpt && ( ! isset( $this->rcptb_selected[ $other->post_type ] ) || $other->ID < $post->ID );
			return array(
				'message' => sprintf(
					$is_hidden
						/* translators: 1: post title, 2: post type name */
						? __( 'Visitors can\'t see this content, because its URL is already used by "%1$s" (%2$s). Please change the slug of one of them.', 'remove-cpt-base' )
						/* translators: 1: post title, 2: post type name */
						: __( 'Visitors can\'t see "%1$s" (%2$s), because its URL is used by this content. Please change the slug of one of them.', 'remove-cpt-base' ),
					wp_strip_all_tags( get_the_title( $other ) ),
					$type->labels->singular_name
				),
				'edit_url' => (string)get_edit_post_link( $other->ID, 'raw' ),
				'edit_label' => __( 'Edit the other one', 'remove-cpt-base' ),
			);
		}
		return null;
	}

	function classic_editor_notice(){
		$screen = get_current_screen();
		if( ! $screen || $screen->base != 'post' || ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) ) return;

		$conflict = $this->get_conflict( get_post() );
		if( ! $conflict ) return;

		echo '<div class="notice notice-warning"><p>' . esc_html( $conflict['message'] );
		if( $conflict['edit_url'] ){
			echo ' <a href="' . esc_url( $conflict['edit_url'] ) . '">' . esc_html( $conflict['edit_label'] ) . '</a>';
		}
		echo '</p></div>';
	}

	function register_conflict_field(){
		register_rest_field( array_merge( array( 'post', 'page' ), $this->rcptb_selected_keys ), 'rcptb_conflict', array(
			'get_callback' => function( $data, $field, $request ){
				// false = not checked, to not slow down lists of posts
				return empty( $request['id'] ) || (int)$request['id'] !== (int)$data['id'] ? false : $this->get_conflict( $data['id'] );
			},
			'schema' => array(
				'description' => 'Other post with the same URL.',
				'type' => array( 'object', 'boolean', 'null' ),
				'context' => array( 'edit' ),
				'readonly' => true,
			),
		));
	}

	// field is refreshed after every save, so notice is always up to date
	function block_editor_notice(){
		$screen = get_current_screen();
		if( ! $screen || $screen->base != 'post' ) return;

		wp_register_script( 'rcptb-editor', false, array( 'wp-data', 'wp-editor', 'wp-notices' ), '6.8', true );
		wp_enqueue_script( 'rcptb-editor' );
		wp_add_inline_script( 'rcptb-editor', "( function( data ){
	var last = '';
	data.subscribe( function(){
		var editor = data.select( 'core/editor' );
		var conflict = editor && editor.getCurrentPostAttribute( 'rcptb_conflict' );
		if( conflict === undefined || conflict === false ) return;
		var message = conflict ? conflict.message : '';
		if( message === last ) return;
		last = message;
		if( conflict ){
			data.dispatch( 'core/notices' ).createWarningNotice( message, {
				id: 'rcptb-conflict',
				actions: conflict.edit_url ? [ { label: conflict.edit_label, url: conflict.edit_url } ] : []
			});
		}else{
			data.dispatch( 'core/notices' ).removeNotice( 'rcptb-conflict' );
		}
	});
} )( window.wp.data );" );
	}

	function redirect_old_url(){
		if( is_preview() || ! is_single() ) return;

		$post = get_queried_object();
		if( ! ( $post instanceof WP_Post ) || ! isset( $this->rcptb_selected[ $post->post_type ] ) ) return;

		$new_url = get_permalink( $post );
		remove_filter( 'post_type_link', array( $this, 'remove_slug' ), 10 );
		$old_url = get_permalink( $post );
		add_filter( 'post_type_link', array( $this, 'remove_slug' ), 10, 3 );
		if( $new_url === $old_url ) return;

		// redirect only if current URL starts with the old one, everything else is solved by WP
		$current_path = $this->get_path( $this->get_current_url() );
		$old_parts = explode( '/', $this->get_path( $old_url ) );
		$current_parts = explode( '/', $current_path );
		if( ! $this->starts_with_path( $current_path, $this->get_path( $old_url ) ) ) return;

		// keep pagination, endpoints and query string
		$rest = array_slice( $current_parts, count( $old_parts ) );
		if( $rest ){
			$new_url = user_trailingslashit( trailingslashit( $new_url ) . implode( '/', $rest ) );
		}
		if( ! empty( $_SERVER['QUERY_STRING'] ) ){
			$new_url = esc_url_raw( $new_url . '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) );
		}

		// URL is from get_permalink and it can be on a different domain, e.g. WPML with domain per language
		wp_redirect( $new_url, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	function fix_request( $query_vars ){
		if( is_admin() || isset( $query_vars['post_type'] ) ) return $query_vars;

		if( 
			! ( isset( $query_vars['error'] ) && $query_vars['error'] == 404 )
			&& ! isset( $query_vars['pagename'] )
			&& ! isset( $query_vars['attachment'] )
			&& ! isset( $query_vars['name'] )
			&& ! isset( $query_vars['category_name'] )
		) return $query_vars;

		foreach( $this->get_request_paths( $query_vars ) as $path ){
			// posts and pages have priority like in WP
			if( $this->is_post_or_page( $path ) ) return $query_vars;

			// test for selected CPTs
			$post_data = get_page_by_path( $path, OBJECT, $this->rcptb_selected_keys );
			if( $post_data instanceof WP_Post ){
				return $this->set_query_vars( $query_vars, $post_data->post_type, $path );
			}

			// deeper matching - pagination, custom endpoints, etc.
			foreach( $this->rcptb_selected_keys as $post_type ){
				$url_query = $this->match_rewrite_rules( $post_type, $path );
				if( $url_query ){
					$query_var = get_post_type_object( $post_type )->query_var;
					if( $this->is_post_or_page( $url_query[ $query_var ] ) ) return $query_vars;
					return $this->set_query_vars( $query_vars, $post_type, $url_query[ $query_var ], $url_query );
				}
			}
		}

		return $query_vars;
	}

	// all possible paths of the current request without home URL path and without permalinks prefix
	function get_request_paths( $query_vars ){
		global $wp_rewrite;

		$web_roots = array( site_url(), home_url() );
		// polylang fix
		if( function_exists('pll_home_url') ){
			$web_roots[] = pll_home_url();
		}

		$paths = array();
		$current_path = $this->get_path( $this->get_current_url() );
		foreach( $web_roots as $web_root ){
			$path = $this->remove_prefix( $current_path, $this->get_path( $web_root ) );

			// clean custom rewrite endpoints
			$path = explode( '/', $path );
			foreach( $path as $i => $path_part ){
				if( $i && isset( $query_vars[ $path_part ] ) ){
					$path = array_slice( $path, 0, $i );
					break;
				}
			}
			$path = implode( '/', $path );

			$paths[] = $path;
			// permalink structure can have a static prefix, e.g. /blog/%postname%/
			$paths[] = $this->remove_prefix( $path, trim( $wp_rewrite->front, '/' ) );
		}

		return array_unique( array_filter( $paths, 'strlen' ) );
	}

	// published post or page is available at the current URL
	function is_post_or_page( $path ){
		// post types have to be an array, otherwise WP is searching also in attachments
		$post_data = get_page_by_path( $path, OBJECT, array( 'post', 'page' ) );
		if( ! ( $post_data instanceof WP_Post ) ) return false;
		$status = get_post_status_object( $post_data->post_status );
		if( ! $status || ! ( $status->public || $status->private ) ) return false;

		// it can have a different URL, e.g. in a different language or when permalink structure contains date
		$post_path = $this->get_path( get_permalink( $post_data ) );
		return $post_path !== '' && $this->starts_with_path( $this->get_path( $this->get_current_url() ), $post_path );
	}

	// find query for this path in rewrite rules of the post type
	function match_rewrite_rules( $post_type, $path ){
		global $wp_rewrite;

		$post_type_object = get_post_type_object( $post_type );
		if( ! $post_type_object || ! $post_type_object->query_var || ! is_array( $wp_rewrite->rules ) ) return false;
		$query_var = $post_type_object->query_var;

		// path with original base slug, e.g. /blog/books/%book%
		$subjects = array();
		$permastruct = $wp_rewrite->get_extra_permastruct( $post_type );
		if( $permastruct ){
			$subjects[] = ltrim( strtok( $permastruct, '%' ), '/' ) . $path;
		}
		// Custom Post Type Permalinks has a placeholder instead of base slug
		if( is_array( $post_type_object->rewrite ) && ! empty( $post_type_object->rewrite['slug'] ) ){
			$front = empty( $post_type_object->rewrite['with_front'] ) ? '' : ltrim( $wp_rewrite->front, '/' );
			$subjects[] = $front . trim( $post_type_object->rewrite['slug'], '/' ) . '/' . $path;
		}
		// other plugins can use query var in their rules
		$subjects[] = $query_var . '/' . $path;

		foreach( array_unique( $subjects ) as $subject ){
			foreach( $wp_rewrite->rules as $pattern => $rewrite ){
				// test only rules for this CPT
				if( ! is_string( $rewrite ) || ! preg_match( '#[?&]' . preg_quote( $query_var, '#' ) . '=#', $rewrite ) ) continue;
				if( ! preg_match( '#^/?' . ltrim( $pattern, '^' ) . '#', $subject, $matches ) ) continue;

				// build URL query array
				parse_str( str_replace( 'index.php?', '', $rewrite ), $url_query );
				foreach( $url_query as $key => $value ){
					if( is_string( $value ) && preg_match( '#^\$matches\[(\d+)\]$#', $value, $index ) ){
						if( isset( $matches[ $index[1] ] ) ){
							$url_query[ $key ] = $matches[ $index[1] ];
						}else{
							unset( $url_query[ $key ] );
						}
					}
				}

				if( empty( $url_query[ $query_var ] ) || ! is_string( $url_query[ $query_var ] ) ) continue;
				// whole path was tested already
				if( $url_query[ $query_var ] === $path ) continue;
				if( get_page_by_path( $url_query[ $query_var ], OBJECT, array( $post_type ) ) instanceof WP_Post ) return $url_query;
			}
		}

		return false;
	}

	function set_query_vars( $query_vars, $post_type, $path, $url_query = array() ){
		$post_type_object = get_post_type_object( $post_type );

		unset( $query_vars['error'] );
		unset( $query_vars['pagename'] );
		unset( $query_vars['attachment'] );
		unset( $query_vars['category_name'] );
		$query_vars['page'] = '';
		$query_vars['name'] = $path;
		$query_vars['post_type'] = $post_type;
		$query_vars[ $post_type ] = $path;
		if( $post_type_object && $post_type_object->query_var ){
			$query_vars[ $post_type_object->query_var ] = $path;
		}

		// solve custom rewrites, pagination, etc.
		unset( $url_query['post_type'] );
		return array_merge( $query_vars, $url_query );
	}

	// render admin settings page
	function admin_options_page(){
		global $wp_post_types; ?>
		<div class="wrap">
			<h2><?php esc_html_e( 'Remove base slug from url for these custom post types:', 'remove-cpt-base' ) ?></h2><?php
			if( isset( $_POST['settings_nonce'] ) && check_admin_referer( 'save_these_settings_' . get_current_user_id(), 'settings_nonce' ) ){
				$old_keys = $this->rcptb_selected_keys;
				$this->rcptb_selected = array();
				foreach( $wp_post_types as $custom_post ){
					if( ! $custom_post->_builtin && isset( $_POST['rcptb_selected'][ $custom_post->name ] ) ){
						$this->rcptb_selected[ $custom_post->name ] = 0;
					}
				}
				$this->rcptb_selected_keys = array_keys( $this->rcptb_selected );

				// autoload, because this option is used on every page load, delete it first because autoload of unchanged option can't be updated
				delete_option( 'rcptb_selected' );
				update_option( 'rcptb_selected', $this->rcptb_selected, true );
				flush_rewrite_rules();
				rcptb_refresh_yoast( array_merge( array_diff( $old_keys, $this->rcptb_selected_keys ), array_diff( $this->rcptb_selected_keys, $old_keys ) ) );
				echo '<div class="below-h2 updated"><p>' . esc_html__( 'Settings saved.', 'remove-cpt-base' ) . '</p></div>';
			} ?>
			<br>
			<form method="POST" action="">
				<?php wp_nonce_field( 'save_these_settings_' . get_current_user_id(), 'settings_nonce' ) ?>
				<table class="widefat" style="width:auto">
					<tbody><?php
						foreach( $wp_post_types as $custom_post ){
							$is_selected = isset( $this->rcptb_selected[ $custom_post->name ] );
							// skip post types without own URLs
							if( $custom_post->_builtin || ( ! $is_selected && ( ! $custom_post->publicly_queryable || ! $custom_post->rewrite ) ) ) continue; ?>
							<tr>
								<td>
									<label>
										<input type="checkbox" name="rcptb_selected[<?php echo esc_attr( $custom_post->name ) ?>]" value="1" <?php checked( $is_selected ) ?>>
										<?php echo esc_html( $custom_post->label ) ?> (<?php echo esc_html( $custom_post->name ) ?>)
									</label>
								</td>
							</tr><?php
						} ?>
					</tbody>
				</table>
				<hr>
				<p class="submit">
					<input type="submit" class="button-primary" value="<?php esc_attr_e( 'Save', 'remove-cpt-base' ) ?>">
				</p>
			</form>
		</div><?php
	}

	function remove_slug( $permalink, $post, $leavename ){
		if( ! isset( $this->rcptb_selected[ $post->post_type ] ) ) return $permalink;

		$post_type_object = get_post_type_object( $post->post_type );
		// rewrite is not an array if it is disabled or if plain permalinks are used
		if( ! $post_type_object || $post_type_object->_builtin || ! is_array( $post_type_object->rewrite ) || empty( $post_type_object->rewrite['slug'] ) ) return $permalink;

		// remove only the first occurrence after domain, the same slug can be used also by the post itself
		$slug = trim( $post_type_object->rewrite['slug'], '/' );
		return preg_replace( '#^((?:[a-z]+:)?//[^/]+)?(.*?)/' . preg_quote( $slug, '#' ) . '/#i', '$1$2/', $permalink, 1 );
	}

	function get_path( $url ){
		return trim( (string)wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	function starts_with_path( $path, $start ){
		return strpos( strtolower( rawurldecode( $path ) ) . '/', strtolower( rawurldecode( $start ) ) . '/' ) === 0;
	}

	function remove_prefix( $path, $prefix ){
		return $prefix !== '' && strpos( $path . '/', $prefix . '/' ) === 0 ? (string)substr( $path, strlen( $prefix ) + 1 ) : $path;
	}

	function get_current_url(){
		$server = array();
		foreach( array( 'HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'REQUEST_SCHEME', 'SERVER_NAME', 'HTTP_HOST' ) as $key ){
			$server[ $key ] = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
		}
		$is_https = ( $server['HTTPS'] && $server['HTTPS'] !== 'off' ) 
			|| $server['SERVER_PORT'] == 443
			|| $server['HTTP_X_FORWARDED_PROTO'] === 'https'
			|| $server['REQUEST_SCHEME'] === 'https';
		$host = $server['HTTP_HOST'] && ( ! $server['SERVER_NAME'] || $server['SERVER_NAME'] == 'localhost' ) ? $server['HTTP_HOST'] : $server['SERVER_NAME'];
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$current_url = ( $is_https ? 'https://' : 'http://' ) . $host . strtok( $request_uri, '?' );
		return apply_filters( 'rcptb_current_url', $current_url );
	}
}

// Yoast SEO has its own table with permalinks, clear them for changed post types and Yoast will generate them again
function rcptb_refresh_yoast( $post_types ){
	if( ! $post_types || ! function_exists('YoastSEO') ) return;
	try{
		$helper = YoastSEO()->helpers->indexable;
		if( ! is_object( $helper ) || ! method_exists( $helper, 'reset_permalink_indexables' ) ) return;
		foreach( $post_types as $post_type ){
			$helper->reset_permalink_indexables( 'post', $post_type );
		}
	}catch( Exception $e ){
		// Yoast SEO is not ready or its code was changed
		return;
	}
}

// resave permalinks
function rcptb_refresh_permalinks(){
	flush_rewrite_rules();
	rcptb_refresh_yoast( array_keys( (array)get_option( 'rcptb_selected', array() ) ) );
}

// clean database
function rcptb_remove_plugin_options(){
	delete_option('rcptb_selected');
}

// load as soon as possible
add_action( 'init', array( 'remove_cpt_base', 'init' ), 99 );
// resave permalinks on activation
register_activation_hook( __FILE__, 'rcptb_refresh_permalinks' );
// resave permalinks on deactivation
register_deactivation_hook( __FILE__, 'rcptb_refresh_permalinks' );
// remove plugin database records on uninstall
register_uninstall_hook( __FILE__, 'rcptb_remove_plugin_options' );
