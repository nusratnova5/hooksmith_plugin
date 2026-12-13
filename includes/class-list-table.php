<?php
/**
 * The snippets list. Loaded only on its own screen, after WP_List_Table.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Snippets as a standard WordPress list table.
 */
final class List_Table extends \WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * Current filters, as Snippets::filter() takes them, plus `s`.
	 *
	 * @var array<string,string>
	 */
	private $args;

	/**
	 * Every snippet matching the search, before the filters.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $rows = array();

	/**
	 * Folder names by id.
	 *
	 * @var array<int,string>
	 */
	private $folders;

	/**
	 * Set up the table from the query args.
	 *
	 * @param array<string,mixed> $get Unslashed query args.
	 */
	public function __construct( array $get ) {
		parent::__construct(
			array(
				'singular' => 'snippet',
				'plural'   => 'snippets',
			)
		);
		$this->args = array();
		foreach ( Actions::LIST_ARGS as $key ) {
			$this->args[ $key ] = isset( $get[ $key ] ) && is_string( $get[ $key ] ) ? sanitize_text_field( $get[ $key ] ) : '';
		}
		if ( '' === $this->args['folder'] ) {
			$this->args['folder'] = '-1';
		}
		$this->folders = array_column( Folders::all(), 'name', 'id' );
	}

	/**
	 * Load, filter and page the rows.
	 */
	public function prepare_items(): void {
		$this->rows = Snippets::search( $this->args['s'] );
		$shown      = Snippets::filter( $this->rows, $this->args );
		$page       = $this->get_pagenum();

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
		$this->items           = array_slice( $shown, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => count( $shown ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'title'      => __( 'Name', 'hooksmith' ),
			'type'       => __( 'Type', 'hooksmith' ),
			'placements' => __( 'Placements', 'hooksmith' ),
			'folder'     => __( 'Folder', 'hooksmith' ),
			'tags'       => __( 'Tags', 'hooksmith' ),
			'status'     => __( 'Status', 'hooksmith' ),
			'updated'    => __( 'Modified', 'hooksmith' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'title'   => array( 'name', false ),
			'updated' => array( 'modified', true ),
		);
	}

	/**
	 * The views above the table.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$current = '' === $this->args['status'] ? 'all' : $this->args['status'];
		$views   = array();
		foreach (
			array(
				'all'      => __( 'All', 'hooksmith' ),
				'active'   => __( 'Active', 'hooksmith' ),
				'inactive' => __( 'Inactive', 'hooksmith' ),
				'errors'   => __( 'Errors', 'hooksmith' ),
			) as $status => $label
		) {
			$views[ $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
				esc_url( Actions::url( Admin::SLUG, 'all' === $status ? array() : array( 'status' => $status ) ) ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				count( Snippets::filter( $this->rows, array( 'status' => $status ) ) )
			);
		}
		return $views;
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		return array(
			'activate'   => __( 'Activate', 'hooksmith' ),
			'deactivate' => __( 'Deactivate', 'hooksmith' ),
			'move'       => __( 'Move to folder', 'hooksmith' ),
			'add_tag'    => __( 'Add tag', 'hooksmith' ),
			'remove_tag' => __( 'Remove tag', 'hooksmith' ),
			'export'     => __( 'Export', 'hooksmith' ),
			'delete'     => __( 'Delete', 'hooksmith' ),
		);
	}

	/**
	 * The bulk folder and tag fields, and the filters.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		echo '<select name="bulk_folder" aria-label="' . esc_attr__( 'Folder to move to', 'hooksmith' ) . '">';
		echo '<option value="">' . esc_html__( 'Move to…', 'hooksmith' ) . '</option>';
		$this->options( array( '0' => __( 'No folder', 'hooksmith' ) ) + $this->folders, '' );
		echo '</select> ';
		echo '<input type="text" name="bulk_tag" maxlength="32" placeholder="' . esc_attr__( 'Tag to add or remove', 'hooksmith' ) . '" /> ';
		echo '</div><div class="alignleft actions">';

		$types = array( '' => __( 'All types', 'hooksmith' ) );
		foreach ( array( 'php', 'css', 'js', 'html' ) as $type ) {
			$types[ $type ] = strtoupper( $type );
		}
		$tags = array(
			''             => __( 'All tags', 'hooksmith' ),
			'__untagged__' => __( 'Untagged', 'hooksmith' ),
		);
		foreach ( $this->rows as $row ) {
			foreach ( $row['tags'] as $tag ) {
				$tags[ mb_strtolower( $tag ) ] = $tag;
			}
		}
		$filters = array(
			'type'   => array( __( 'Filter by type', 'hooksmith' ), $types ),
			'folder' => array(
				__( 'Filter by folder', 'hooksmith' ),
				array(
					'-1' => __( 'All folders', 'hooksmith' ),
					'0'  => __( 'No folder', 'hooksmith' ),
				) + $this->folders,
			),
			'tag'    => array( __( 'Filter by tag', 'hooksmith' ), $tags ),
		);
		foreach ( $filters as $name => list( $label, $choices ) ) {
			echo '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '">';
			$this->options( $choices, 'tag' === $name ? mb_strtolower( $this->args[ $name ] ) : $this->args[ $name ] );
			echo '</select> ';
		}
		submit_button( __( 'Filter', 'hooksmith' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Print <option> elements.
	 *
	 * @param array<int|string,string> $choices  Value => label.
	 * @param string                   $selected Selected value.
	 */
	private function options( array $choices, string $selected ): void {
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	/**
	 * Empty table text.
	 */
	public function no_items(): void {
		$filtered = '' !== $this->args['s'] || '' !== $this->args['status'] || '' !== $this->args['type'] || '' !== $this->args['tag'] || '-1' !== $this->args['folder'];
		echo esc_html( $filtered ? __( 'No snippets match.', 'hooksmith' ) : __( 'No snippets yet.', 'hooksmith' ) );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="snippet[]" value="%1$d" aria-label="%2$s" />',
			(int) $item['id'],
			esc_attr__( 'Select snippet', 'hooksmith' )
		);
	}

	/**
	 * Name, row actions, review notes and the last error.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_title( $item ): string {
		$id    = (int) $item['id'];
		$edit  = Actions::url( Admin::SLUG, array( 'id' => $id ) );
		$title = '' === (string) $item['title'] ? __( '(untitled)', 'hooksmith' ) : (string) $item['title'];
		$out   = '<strong><a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a></strong>';

		if ( Conditions::from_db( (string) wp_json_encode( $item['conditions'] ) ) !== Conditions::DEFAULTS ) {
			$out .= ' <span class="hksm-badge">' . esc_html__( 'Conditions', 'hooksmith' ) . '</span>';
		}
		foreach ( Snippets::notes( Snippets::prepare( $item, false ) ) as $note ) {
			$out .= '<p class="hksm-note">' . esc_html( $note ) . '</p>';
		}
		if ( '' !== (string) $item['error_message'] ) {
			$out .= '<p class="hksm-error">' . esc_html(
				sprintf(
					/* translators: 1: line number, 2: error message. */
					__( 'Last error (line %1$d): %2$s', 'hooksmith' ),
					(int) $item['error_line'],
					$item['error_message']
				)
			) . '</p>';
		}

		// The links carry the view and filters, so the list comes back as it was.
		$view = array_filter( $this->args, static fn( string $value ): bool => '' !== $value );
		if ( '-1' === $view['folder'] ) {
			unset( $view['folder'] );
		}
		$link    = static function ( string $action, string $label, string $css = '' ) use ( $id, $view ): string {
			$url = wp_nonce_url(
				Actions::url(
					Admin::SLUG,
					array_merge(
						$view,
						array(
							'action' => $action,
							'id'     => $id,
						)
					)
				),
				'hksm_row_' . $id
			);
			return '<a href="' . esc_url( $url ) . '"' . ( '' === $css ? '' : ' class="' . esc_attr( $css ) . '"' ) . '>' . esc_html( $label ) . '</a>';
		};
		$actions = array(
			'edit' => '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'hooksmith' ) . '</a>',
		);
		if ( $item['enabled'] ) {
			$actions['deactivate'] = $link( 'deactivate', __( 'Deactivate', 'hooksmith' ) );
		} else {
			$actions['activate'] = $link( 'activate', __( 'Activate', 'hooksmith' ) );
		}
		$actions['duplicate'] = $link( 'duplicate', __( 'Duplicate', 'hooksmith' ) );
		$actions['export']    = $link( 'export', __( 'Export', 'hooksmith' ) );
		if ( '' !== (string) $item['error_message'] ) {
			$actions['clear_error'] = $link( 'clear_error', __( 'Clear error', 'hooksmith' ) );
		}
		$actions['delete'] = $link( 'delete', __( 'Delete', 'hooksmith' ), 'hksm-confirm' );

		return $out . $this->row_actions( $actions );
	}

	/**
	 * The other columns.
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'type':
				return esc_html( strtoupper( (string) $item['type'] ) );
			case 'placements':
				$out = array();
				foreach ( (array) $item['placements'] as $placement ) {
					$hook  = (string) ( $placement['hook'] ?? '' );
					$out[] = '@shortcode' === $hook ? '[' . ( $placement['shortcode'] ?? '' ) . ']' : ( '@root' === $hook ? __( 'Root', 'hooksmith' ) : $hook );
				}
				return esc_html( implode( ', ', $out ) );
			case 'folder':
				return esc_html( $this->folders[ (int) $item['folder_id'] ] ?? '' );
			case 'tags':
				return esc_html( implode( ', ', (array) $item['tags'] ) );
			case 'status':
				return esc_html( $item['enabled'] ? __( 'Active', 'hooksmith' ) : __( 'Inactive', 'hooksmith' ) );
			case 'updated':
				return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $item['updated_at'] . ' UTC' ) ) );
		}
		return '';
	}
}
