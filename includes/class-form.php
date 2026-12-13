<?php
/**
 * The add/edit screen: the form, and reading it back.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One snippet's form.
 */
final class Form {

	/**
	 * Read the posted fields as Snippets::validate() takes them. Only the fields that were sent are returned.
	 *
	 * @param array<string,mixed> $post Unslashed form fields.
	 * @return array<string,mixed>
	 */
	public static function input( array $post ): array {
		$input = array_intersect_key( $post, array_flip( array( 'title', 'type', 'enabled', 'folder_id' ) ) );

		// Browsers send textarea line ends as CRLF. The text is otherwise kept exactly as typed.
		foreach ( array( 'code', 'description' ) as $key ) {
			if ( isset( $post[ $key ] ) ) {
				$input[ $key ] = str_replace( "\r\n", "\n", (string) $post[ $key ] );
			}
		}
		if ( isset( $post['tags'] ) ) {
			$input['tags'] = self::split( (string) $post['tags'], '/,/' );
		}
		if ( isset( $post['placements'] ) ) {
			$input['placements'] = array();
			foreach ( array_filter( (array) $post['placements'], 'is_array' ) as $sent ) {
				list( $hook ) = explode( '|', (string) ( $sent['preset'] ?? '' ) );
				if ( '@custom' === $hook ) {
					$hook = trim( (string) ( $sent['custom'] ?? '' ) );
				}
				$placement = array(
					'hook'      => $hook,
					'shortcode' => '@shortcode' === $hook ? trim( (string) ( $sent['shortcode'] ?? '' ) ) : '',
				);
				if ( '' !== (string) ( $sent['priority'] ?? '' ) ) {
					$placement['priority'] = $sent['priority'];
				}
				$input['placements'][] = $placement;
			}
		}
		if ( isset( $post['conditions'] ) && is_array( $post['conditions'] ) ) {
			$sent                = $post['conditions'];
			$input['conditions'] = array(
				'where' => (string) ( $sent['where'] ?? 'any' ),
				'who'   => (string) ( $sent['who'] ?? 'any' ),
				// An unticked box means no condition; a ticked box with nothing in it is refused on save.
				'pages' => empty( $sent['pages_on'] ) ? null : array_map(
					static fn( $page ) => json_decode( (string) $page, true ),
					array_values( (array) ( $sent['pages'] ?? array() ) )
				),
				'urls'  => empty( $sent['urls_on'] ) ? null : self::split( (string) ( $sent['urls'] ?? '' ), '/\r?\n/' ),
			);
		}
		return $input;
	}

	/**
	 * Trimmed, non-empty parts of a text field.
	 *
	 * @param string $text    Text.
	 * @param string $pattern Separator.
	 * @return string[]
	 */
	private static function split( string $text, string $pattern ): array {
		return array_values( array_filter( array_map( 'trim', (array) preg_split( $pattern, $text ) ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * The placements offered in the form. `hook` @custom means "type a hook name".
	 *
	 * @return array<int,array{key:string,label:string,hook:string,priority:int,types:string[]}>
	 */
	public static function presets(): array {
		$all = array( 'php', 'css', 'js', 'html' );
		$web = array( 'css', 'js', 'html' );
		$php = array( 'php' );

		return array_map(
			static fn( array $p ): array => array(
				'key'      => $p[1] . '|' . $p[2],
				'label'    => $p[0],
				'hook'     => $p[1],
				'priority' => $p[2],
				'types'    => $p[3],
			),
			array(
				array( __( 'Root (runs before other plugins)', 'hooksmith' ), '@root', 10, $php ),
				array( __( 'Plugins loaded', 'hooksmith' ), 'plugins_loaded', 10, $php ),
				array( __( 'Init', 'hooksmith' ), 'init', 10, $php ),
				array( __( 'Frontend head', 'hooksmith' ), 'wp_head', 10, $all ),
				array( __( 'Head, after page builders', 'hooksmith' ), 'wp_head', 1000000, $web ),
				array( __( 'Body open', 'hooksmith' ), 'wp_body_open', 10, $all ),
				array( __( 'Frontend footer', 'hooksmith' ), 'wp_footer', 10, $all ),
				array( __( 'Admin head', 'hooksmith' ), 'admin_head', 10, $all ),
				array( __( 'Admin footer', 'hooksmith' ), 'admin_footer', 10, $all ),
				array( __( 'Login head', 'hooksmith' ), 'login_head', 10, $all ),
				array( __( 'Login footer', 'hooksmith' ), 'login_footer', 10, $all ),
				array( __( 'Shortcode', 'hooksmith' ), '@shortcode', 10, array( 'php', 'html' ) ),
				array( __( 'Custom hook', 'hooksmith' ), '@custom', 10, $all ),
			)
		);
	}

	/**
	 * Help under a placement.
	 *
	 * @return array{php:array<string,string>,web:array<string,string>}
	 */
	public static function help(): array {
		return array(
			'php' => array(
				'@root'      => __( "Runs as Hooksmith loads, before other plugins on this site. Other plugins' functions aren't available yet: use Plugins loaded for that. Network-active plugins and mu-plugins always load earlier.", 'hooksmith' ),
				'@shortcode' => __( '$atts, $content and $tag are available. Echo or return the output.', 'hooksmith' ),
				'default'    => __( 'Return a value to change it (filters). Return nothing to leave it. To return null, use add_filter() in a Plugins loaded snippet.', 'hooksmith' ),
			),
			'web' => array(
				'custom' => __( 'Custom hook: this prints wherever the hook runs. Use a hook that runs while the page is printing.', 'hooksmith' ),
			),
		);
	}

	/**
	 * Print the form.
	 *
	 * @param array<string,mixed>|null $row     Stored snippet, or null for a new one.
	 * @param array<string,mixed>|null $refused A save that was refused: array{error:\WP_Error,input:array}.
	 */
	public static function render( ?array $row, ?array $refused = null ): void {
		$values = array_merge(
			array(
				'title'       => '',
				'description' => '',
				'type'        => 'php',
				'code'        => '',
				'placements'  => null,
				'enabled'     => true,
				'folder_id'   => 0,
				'tags'        => array(),
				'conditions'  => Conditions::DEFAULTS,
			),
			(array) $row,
			(array) ( $refused['input'] ?? array() )
		);
		$id     = $row ? (int) $row['id'] : 0;
		$type   = (string) $values['type'];

		$placements = $values['placements'] ? $values['placements'] : array(
			array( 'hook' => 'php' === $type ? 'plugins_loaded' : 'wp_head' ),
		);
		$conditions = array_merge( Conditions::DEFAULTS, (array) $values['conditions'] );

		if ( $refused ) {
			wp_admin_notice( esc_html( $refused['error']->get_error_message() ), array( 'type' => 'error' ) );
		} elseif ( $row ) {
			self::status( $row );
		}

		$data = $refused ? (array) $refused['error']->get_error_data() : array();
		$url  = $id ? Actions::url( Admin::SLUG, array( 'id' => $id ) ) : Actions::url( 'hooksmith-new' );

		echo '<form method="post" id="hksm-form" action="' . esc_url( $url ) . '" data-id="' . esc_attr( (string) $id ) . '"';
		echo $refused ? ' data-dirty="1"' : '';
		echo isset( $data['line'] ) ? ' data-error-line="' . esc_attr( (string) (int) $data['line'] ) . '"' : '';
		echo '>';
		wp_nonce_field( 'hksm_save_' . $id );
		echo '<input type="hidden" name="hksm_save" value="1">';

		echo '<p><input type="text" name="title" id="hksm-title" class="widefat" maxlength="255" value="' . esc_attr( (string) $values['title'] ) . '" placeholder="' . esc_attr__( 'Snippet title', 'hooksmith' ) . '" aria-label="' . esc_attr__( 'Title', 'hooksmith' ) . '"></p>';

		echo '<p><label for="hksm-type">' . esc_html__( 'Type', 'hooksmith' ) . '</label> <select name="type" id="hksm-type">';
		foreach ( array( 'php', 'css', 'js', 'html' ) as $choice ) {
			echo '<option value="' . esc_attr( $choice ) . '"' . selected( $choice, $type, false ) . '>' . esc_html( strtoupper( $choice ) ) . '</option>';
		}
		echo '</select></p>';

		// The parser drops one newline right after <textarea>, so one is always added before the value.
		echo '<textarea name="code" id="hksm-code" class="widefat code" rows="20" spellcheck="false" aria-label="' . esc_attr__( 'Code', 'hooksmith' ) . '">' . "\n" . esc_textarea( (string) $values['code'] ) . '</textarea>';

		echo '<p><label for="hksm-description">' . esc_html__( 'Description', 'hooksmith' ) . '</label><br>';
		echo '<textarea name="description" id="hksm-description" class="widefat" rows="3">' . "\n" . esc_textarea( (string) $values['description'] ) . '</textarea></p>';

		self::placements_box( $placements, $type );
		self::conditions_box( $conditions );
		self::organise_box( $values );

		submit_button( __( 'Save', 'hooksmith' ) );
		echo '</form>';
	}

	/**
	 * Review notes, the last error and the other actions of a stored snippet.
	 *
	 * @param array<string,mixed> $row Stored snippet.
	 */
	private static function status( array $row ): void {
		$id   = (int) $row['id'];
		$link = static function ( string $action, string $label, string $css = '' ) use ( $id ): string {
			$url = wp_nonce_url(
				Actions::url(
					Admin::SLUG,
					array(
						'action' => $action,
						'id'     => $id,
					)
				),
				'hksm_row_' . $id
			);
			return '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $css ) . '">' . esc_html( $label ) . '</a>';
		};

		foreach ( Snippets::notes( Snippets::prepare( $row, false ) ) as $note ) {
			wp_admin_notice( esc_html( $note ), array( 'type' => 'warning' ) );
		}
		if ( '' !== (string) $row['error_message'] ) {
			/* translators: 1: line number, 2: error message. */
			$text = sprintf( __( 'Last error (line %1$d): %2$s', 'hooksmith' ), (int) $row['error_line'], $row['error_message'] );
			wp_admin_notice( esc_html( $text ) . ' ' . $link( 'clear_error', __( 'Clear error', 'hooksmith' ) ), array( 'type' => 'error' ) );
		}
		echo '<p class="hksm-actions">';
		echo $link( 'duplicate', __( 'Duplicate', 'hooksmith' ) ) . ' | '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $link.
		echo $link( 'export', __( 'Export', 'hooksmith' ) ) . ' | '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $link.
		echo $link( 'delete', __( 'Delete', 'hooksmith' ), 'hksm-confirm submitdelete' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $link.
		echo '</p>';
	}

	/**
	 * The placement rows, and an empty row to copy when adding one.
	 *
	 * @param array<int,array<string,mixed>> $placements Placements.
	 * @param string                         $type       Snippet type.
	 */
	private static function placements_box( array $placements, string $type ): void {
		echo '<div class="postbox hksm-box"><div class="inside"><h2>' . esc_html__( 'Placements', 'hooksmith' ) . '</h2><div id="hksm-placements">';
		foreach ( array_values( $placements ) as $i => $placement ) {
			self::placement_row( (string) $i, $placement, $type );
		}
		echo '</div><p><button type="button" class="button hksm-add-placement">' . esc_html__( 'Add placement', 'hooksmith' ) . '</button></p>';
		echo '<template id="hksm-placement-row">';
		self::placement_row( '__i__', array( 'hook' => 'wp_footer' ), $type );
		echo '</template></div></div>';
	}

	/**
	 * One placement row.
	 *
	 * @param string              $i         Row index.
	 * @param array<string,mixed> $placement Placement.
	 * @param string              $type      Snippet type.
	 */
	private static function placement_row( string $i, array $placement, string $type ): void {
		$hook     = (string) ( $placement['hook'] ?? '' );
		$priority = (string) ( $placement['priority'] ?? 10 );
		$presets  = array_values( array_filter( self::presets(), static fn( array $p ): bool => in_array( $type, $p['types'], true ) ) );

		// The preset with this hook and priority, else with this hook, else "Custom hook".
		$selected = '';
		foreach ( $presets as $preset ) {
			if ( $preset['hook'] === $hook && ( '' === $selected || (string) $preset['priority'] === $priority ) ) {
				$selected = $preset['key'];
			}
		}
		$custom = '' === $selected;
		if ( $custom ) {
			$selected = '@custom|10';
		}
		$help = self::help();
		if ( 'php' === $type ) {
			$text = $help['php'][ $hook ] ?? $help['php']['default'];
		} else {
			$text = $custom && '' !== $hook ? $help['web']['custom'] : '';
		}
		$name = 'placements[' . $i . ']';

		echo '<div class="hksm-placement">';
		echo '<select name="' . esc_attr( $name ) . '[preset]" class="hksm-preset" aria-label="' . esc_attr__( 'Where', 'hooksmith' ) . '">';
		foreach ( $presets as $preset ) {
			echo '<option value="' . esc_attr( $preset['key'] ) . '"' . selected( $preset['key'], $selected, false ) . '>' . esc_html( $preset['label'] ) . '</option>';
		}
		echo '</select> ';
		echo '<input type="text" name="' . esc_attr( $name ) . '[custom]" class="hksm-custom code" value="' . esc_attr( $custom ? $hook : '' ) . '" placeholder="' . esc_attr__( 'Hook name', 'hooksmith' ) . '" aria-label="' . esc_attr__( 'Hook name', 'hooksmith' ) . '"> ';
		echo '<input type="text" name="' . esc_attr( $name ) . '[shortcode]" class="hksm-shortcode code" value="' . esc_attr( (string) ( $placement['shortcode'] ?? '' ) ) . '" placeholder="' . esc_attr__( 'Shortcode name', 'hooksmith' ) . '" aria-label="' . esc_attr__( 'Shortcode name', 'hooksmith' ) . '"> ';
		echo '<input type="number" name="' . esc_attr( $name ) . '[priority]" class="small-text hksm-priority" value="' . esc_attr( $priority ) . '" aria-label="' . esc_attr__( 'Priority', 'hooksmith' ) . '"> ';
		echo '<button type="button" class="button-link button-link-delete hksm-remove-placement">' . esc_html__( 'Remove placement', 'hooksmith' ) . '</button>';
		echo '<p class="description hksm-help">' . esc_html( $text ) . '</p>';
		echo '</div>';
	}

	/**
	 * Where, Who, Specific pages and Specific URLs.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 */
	private static function conditions_box( array $conditions ): void {
		$choices = array(
			'where' => array(
				__( 'Where', 'hooksmith' ),
				array(
					'any'   => __( 'Everywhere', 'hooksmith' ),
					'front' => __( 'Front end only', 'hooksmith' ),
					'admin' => __( 'Admin only', 'hooksmith' ),
				),
			),
			'who'   => array(
				__( 'Who', 'hooksmith' ),
				array(
					'any' => __( 'Everyone', 'hooksmith' ),
					'in'  => __( 'Logged in', 'hooksmith' ),
					'out' => __( 'Logged out', 'hooksmith' ),
				),
			),
		);

		echo '<div class="postbox hksm-box"><div class="inside"><h2>' . esc_html__( 'Conditions', 'hooksmith' ) . '</h2><p>';
		foreach ( $choices as $key => list( $label, $options ) ) {
			echo '<label>' . esc_html( $label ) . ' <select name="conditions[' . esc_attr( $key ) . ']" id="hksm-' . esc_attr( $key ) . '">';
			foreach ( $options as $value => $text ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $value, (string) $conditions[ $key ], false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select></label> ';
		}
		echo '</p><p class="hksm-cache-warning"' . ( 'any' === $conditions['who'] ? ' hidden' : '' ) . '>';
		echo esc_html__( 'A page cache serves the same page to everyone. Exclude these pages from the cache, or this condition may not work.', 'hooksmith' ) . '</p>';

		$pages  = $conditions['pages'];
		$labels = Conditions::page_labels( $conditions );
		echo '<p><label><input type="checkbox" name="conditions[pages_on]" value="1" id="hksm-pages-on"' . checked( null !== $pages, true, false ) . '> ' . esc_html__( 'Only on specific pages', 'hooksmith' ) . '</label></p>';
		echo '<div class="hksm-pages"><ul id="hksm-page-list">';
		foreach ( (array) $pages as $page ) {
			if ( isset( $page['missing'] ) ) {
				/* translators: %s: post type and path of a page that was not found. */
				$label = sprintf( __( 'Page not found: %s', 'hooksmith' ), $page['missing']['type'] . ' ' . $page['missing']['path'] );
			} else {
				$label = $labels[ (int) ( $page['id'] ?? 0 ) ] ?? '#' . (int) ( $page['id'] ?? 0 );
			}
			echo '<li><input type="hidden" name="conditions[pages][]" value="' . esc_attr( (string) wp_json_encode( $page ) ) . '"><span>' . esc_html( $label ) . '</span> ';
			echo '<button type="button" class="button-link button-link-delete hksm-remove-page">' . esc_html__( 'Remove', 'hooksmith' ) . '</button></li>';
		}
		echo '</ul><input type="search" id="hksm-page-search" class="regular-text" placeholder="' . esc_attr__( 'Search pages…', 'hooksmith' ) . '" aria-label="' . esc_attr__( 'Search pages…', 'hooksmith' ) . '"></div>';

		$urls = $conditions['urls'];
		echo '<p><label><input type="checkbox" name="conditions[urls_on]" value="1" id="hksm-urls-on"' . checked( null !== $urls, true, false ) . '> ' . esc_html__( 'Only on specific URLs', 'hooksmith' ) . '</label></p>';
		echo '<div class="hksm-urls"><textarea name="conditions[urls]" class="widefat code" rows="3" aria-label="' . esc_attr__( 'URL rules, one per line', 'hooksmith' ) . '">' . "\n" . esc_textarea( implode( "\n", (array) $urls ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One path per line, such as /shop or /blog/*.', 'hooksmith' ) . '</p></div>';
		echo '</div></div>';
	}

	/**
	 * Folder, tags and on/off.
	 *
	 * @param array<string,mixed> $values Form values.
	 */
	private static function organise_box( array $values ): void {
		echo '<div class="postbox hksm-box"><div class="inside"><p><label>' . esc_html__( 'Folder', 'hooksmith' ) . ' <select name="folder_id"><option value="0">' . esc_html__( 'No folder', 'hooksmith' ) . '</option>';
		foreach ( Folders::all() as $folder ) {
			echo '<option value="' . esc_attr( (string) $folder['id'] ) . '"' . selected( $folder['id'], (int) $values['folder_id'], false ) . '>' . esc_html( $folder['name'] ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>' . esc_html__( 'Tags (separated by commas)', 'hooksmith' ) . ' <input type="text" name="tags" class="regular-text" value="' . esc_attr( implode( ', ', (array) $values['tags'] ) ) . '"></label></p>';
		echo '<p><input type="hidden" name="enabled" value="0"><label><input type="checkbox" name="enabled" value="1"' . checked( (bool) $values['enabled'], true, false ) . '> ' . esc_html__( 'Enabled', 'hooksmith' ) . '</label></p>';
		echo '</div></div>';
	}
}
