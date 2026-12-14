<?php
/**
 * The Conditions box of the edit screen: groups of rules, and reading them back from the form.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Saved rules are printed by PHP; the script adds groups and rules by copying the printed templates.
 */
final class Conditions_Box {

	/**
	 * The box.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 */
	public static function render( array $conditions ): void {
		$groups = array_values( (array) ( $conditions['groups'] ?? array() ) );
		$types  = Rules::types();
		$varies = false;
		foreach ( $groups as $group ) {
			foreach ( $group as $rule ) {
				$varies = $varies || ! empty( $types[ $rule['r'] ]['varies'] );
			}
		}

		echo '<div class="postbox hksm-box" id="hksm-conditions"><div class="inside"><h2>' . esc_html__( 'Conditions', 'hooksmith' ) . '</h2>';
		echo '<p>' . esc_html__( 'Run when ANY group matches. A group matches when all its rules do. With no groups, the snippet runs wherever its placements do.', 'hooksmith' ) . '</p>';
		echo '<p class="hksm-cache-warning"' . ( $varies ? '' : ' hidden' ) . '>' . esc_html__( 'A page cache serves the same page to everyone. Exclude these pages from the cache, or this condition may not work.', 'hooksmith' ) . '</p>';
		echo '<input type="hidden" name="conditions[box]" value="1">';

		echo '<div class="hksm-groups">';
		foreach ( $groups as $g => $group ) {
			self::group( (string) $g, array_values( $group ) );
		}
		echo '</div><p><button type="button" class="button hksm-add-group">' . esc_html__( 'Add group', 'hooksmith' ) . '</button></p>';

		echo '<template id="hksm-group-template">';
		self::group( '__g__', array() );
		echo '</template>';
		foreach ( $types as $type => $info ) {
			echo '<template class="hksm-rule-template" data-type="' . esc_attr( $type ) . '">';
			self::rule(
				'__g__',
				'__r__',
				array(
					'r'  => $type,
					'op' => $info['ops'][0],
					'v'  => null,
				)
			);
			echo '</template>';
		}
		echo '</div></div>';
	}

	/**
	 * One group.
	 *
	 * @param string                         $g     Group index.
	 * @param array<int,array<string,mixed>> $rules Its rules.
	 */
	private static function group( string $g, array $rules ): void {
		echo '<div class="hksm-group" data-g="' . esc_attr( $g ) . '"><p class="hksm-or">' . esc_html__( 'OR', 'hooksmith' ) . '</p><div class="hksm-rules">';
		foreach ( $rules as $r => $rule ) {
			self::rule( $g, (string) $r, $rule );
		}
		echo '</div><p><button type="button" class="button hksm-add-rule">' . esc_html__( 'Add rule', 'hooksmith' ) . '</button> ';
		echo '<button type="button" class="button-link button-link-delete hksm-remove-group">' . esc_html__( 'Remove group', 'hooksmith' ) . '</button></p></div>';
	}

	/**
	 * One rule row: what, is or is not, value.
	 *
	 * @param string              $g    Group index.
	 * @param string              $r    Rule index.
	 * @param array<string,mixed> $rule Rule.
	 */
	private static function rule( string $g, string $r, array $rule ): void {
		$types = Rules::types();
		$type  = (string) $rule['r'];
		if ( ! isset( $types[ $type ] ) ) {
			return;
		}
		$info = $types[ $type ];
		$name = 'conditions[groups][' . $g . '][' . $r . ']';

		echo '<div class="hksm-rule" data-rule="' . esc_attr( $type ) . '">';
		echo '<select name="' . esc_attr( $name ) . '[r]" class="hksm-rule-type" aria-label="' . esc_attr__( 'Rule', 'hooksmith' ) . '">';
		foreach ( $types as $key => $other ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $type, false ) . '>' . esc_html( $other['label'] ) . '</option>';
		}
		echo '</select> <select name="' . esc_attr( $name ) . '[op]" class="hksm-rule-op" aria-label="' . esc_attr__( 'Operator', 'hooksmith' ) . '">';
		foreach ( $info['ops'] as $op ) {
			echo '<option value="' . esc_attr( $op ) . '"' . selected( $op, (string) $rule['op'], false ) . '>' . esc_html( 'is' === $op ? __( 'is', 'hooksmith' ) : __( 'is not', 'hooksmith' ) ) . '</option>';
		}
		echo '</select> <span class="hksm-rule-value">';
		self::value( $name . '[v]', $info, $rule );
		echo '</span> <button type="button" class="button-link button-link-delete hksm-remove-rule">' . esc_html__( 'Remove', 'hooksmith' ) . '</button></div>';
	}

	/**
	 * The value control of a rule.
	 *
	 * @param string              $name Field name.
	 * @param array<string,mixed> $info The rule type.
	 * @param array<string,mixed> $rule Rule.
	 */
	private static function value( string $name, array $info, array $rule ): void {
		$value = $rule['v'];
		switch ( $info['input'] ) {
			case 'select':
				echo '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr__( 'Value', 'hooksmith' ) . '">';
				foreach ( $info['choices'] as $key => $label ) {
					echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
				break;

			case 'checks':
				$chosen = array_values( (array) $value );
				foreach ( $info['choices'] as $key => $label ) {
					self::check( $name, (string) $key, $label, in_array( $key, $chosen, true ) );
				}
				// A value that isn't offered now (not found, or its plugin is off) stays ticked until unticked.
				$labels = Rules::labels( $rule );
				foreach ( $chosen as $i => $item ) {
					if ( is_array( $item ) || ! isset( $info['choices'][ $item ] ) ) {
						self::check( $name, is_array( $item ) ? (string) wp_json_encode( $item ) : (string) $item, $labels[ $i ] ?? '', true );
					}
				}
				break;

			case 'code':
				// The newline after the tag is the one the browser drops, so the code's own first line stays.
				echo '<textarea name="' . esc_attr( $name ) . '" class="widefat code hksm-code" rows="4" spellcheck="false" aria-label="' . esc_attr__( 'PHP code', 'hooksmith' ) . '">' . "\n" . esc_textarea( is_string( $value ) ? $value : '' ) . '</textarea>';
				echo '<span class="description">' . esc_html__( "Return true to match. Runs each time the snippet would run. On Root, WordPress user functions don't exist yet.", 'hooksmith' ) . '</span>';
				break;

			case 'time':
				foreach ( array(
					'from' => __( 'From', 'hooksmith' ),
					'to'   => __( 'To', 'hooksmith' ),
				) as $key => $label ) {
					echo '<label>' . esc_html( $label ) . ' <input type="time" name="' . esc_attr( $name ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) ( $value[ $key ] ?? '' ) ) . '"></label> ';
				}
				break;

			case 'urls':
				// The parser drops one newline right after <textarea>, so one is always added before the value.
				echo '<textarea name="' . esc_attr( $name ) . '" class="widefat code" rows="3" aria-label="' . esc_attr__( 'URL rules, one per line', 'hooksmith' ) . '">' . "\n" . esc_textarea( implode( "\n", (array) $value ) ) . '</textarea>';
				echo '<span class="description">' . esc_html__( 'One path per line, such as /shop or /blog/*.', 'hooksmith' ) . '</span>';
				break;

			case 'search':
				$values = array_values( (array) $value );
				$labels = Rules::labels( $rule );
				echo '<input type="hidden" class="hksm-items-value" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) wp_json_encode( $values ) ) . '">';
				echo '<ul class="hksm-items">';
				foreach ( $values as $i => $item ) {
					echo '<li data-value="' . esc_attr( (string) wp_json_encode( $item ) ) . '"><span>' . esc_html( $labels[ $i ] ?? '' ) . '</span> ';
					echo '<button type="button" class="button-link button-link-delete hksm-remove-item">' . esc_html__( 'Remove', 'hooksmith' ) . '</button></li>';
				}
				echo '</ul><input type="search" class="regular-text hksm-search" data-source="' . esc_attr( $info['source'] ) . '" placeholder="' . esc_attr( $info['placeholder'] ) . '" aria-label="' . esc_attr( $info['placeholder'] ) . '">';
				break;
		}
	}

	/**
	 * One tick box of a list rule.
	 *
	 * @param string $name    Field name.
	 * @param string $value   Value.
	 * @param string $label   Label.
	 * @param bool   $checked Ticked.
	 */
	private static function check( string $name, string $value, string $label, bool $checked ): void {
		echo '<label class="hksm-check"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label> ';
	}

	/**
	 * The conditions a form sent, in the shape Conditions::normalize() takes. A form that lost fields on the way
	 * (PHP's max_input_vars) has no closing marker and is marked incomplete, so rules are never dropped unnoticed.
	 *
	 * @param array<string,mixed> $sent The posted "conditions" fields.
	 * @return array<string,mixed>
	 */
	public static function from_post( array $sent ): array {
		if ( empty( $sent['complete'] ) ) {
			return array( 'incomplete' => true );
		}
		$types  = Rules::types();
		$groups = array();
		foreach ( array_values( (array) ( $sent['groups'] ?? array() ) ) as $group ) {
			$rules = array();
			foreach ( array_values( array_filter( (array) $group, 'is_array' ) ) as $rule ) {
				$type = (string) ( $rule['r'] ?? '' );
				$v    = $rule['v'] ?? '';
				switch ( $types[ $type ]['input'] ?? '' ) {
					case 'code':
						$v = str_replace( array( "\r\n", "\r" ), "\n", is_string( $v ) ? $v : '' );
						break;
					case 'checks':
						$numeric = ! empty( $types[ $type ]['numeric'] );
						$v       = array_map(
							static function ( $item ) use ( $numeric ) {
								$item = (string) $item;
								if ( str_starts_with( $item, '{' ) ) {
									return json_decode( $item, true );
								}
								return $numeric && ctype_digit( $item ) ? (int) $item : $item;
							},
							array_values( (array) ( $v ? $v : array() ) )
						);
						break;
					case 'urls':
						$v = Form::split( is_string( $v ) ? $v : '', '/\r?\n/' );
						break;
					case 'search':
						$v = is_string( $v ) && '' !== $v ? json_decode( $v, true ) : array();
						break;
				}
				$rules[] = array(
					'r'  => $type,
					'op' => (string) ( $rule['op'] ?? 'is' ),
					'v'  => $v,
				);
			}
			$groups[] = $rules;
		}
		return array( 'groups' => $groups );
	}
}
