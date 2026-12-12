/**
 * CodeMirror 6 editor wrapped for React.
 */
import { useEffect, useRef } from '@wordpress/element';
import { EditorView, basicSetup } from 'codemirror';
import { Compartment, EditorState, Prec } from '@codemirror/state';
import { Decoration, keymap } from '@codemirror/view';
import { php } from '@codemirror/lang-php';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { html } from '@codemirror/lang-html';
import { oneDark } from '@codemirror/theme-one-dark';

function language( type ) {
	switch ( type ) {
		case 'css':
			return css();
		case 'js':
			return javascript();
		case 'html':
			return html();
		default:
			// Snippets usually start without "<?php", so parse as plain PHP.
			return php( { plain: true } );
	}
}

function errorHighlight( line ) {
	if ( ! line ) {
		return [];
	}
	return EditorView.decorations.of( ( view ) => {
		const doc = view.state.doc;
		const at = doc.line( Math.min( line, doc.lines ) ).from;
		return Decoration.set( [
			Decoration.line( { class: 'hksm-error-line' } ).range( at ),
		] );
	} );
}

export default function CodeEditor( {
	value,
	type,
	errorLine,
	onChange,
	onSave,
	readOnly = false,
} ) {
	const parent = useRef();
	const view = useRef();
	const lang = useRef( new Compartment() );
	const error = useRef( new Compartment() );
	const callbacks = useRef();
	callbacks.current = { onChange, onSave };

	useEffect( () => {
		view.current = new EditorView( {
			parent: parent.current,
			state: EditorState.create( {
				doc: value,
				extensions: [
					Prec.high(
						keymap.of( [
							{
								key: 'Mod-s',
								preventDefault: true,
								run: () => {
									if ( callbacks.current.onSave ) {
										callbacks.current.onSave();
									}
									return true;
								},
							},
						] )
					),
					basicSetup,
					oneDark,
					lang.current.of( language( type ) ),
					error.current.of( errorHighlight( errorLine ) ),
					EditorState.readOnly.of( readOnly ),
					EditorView.editable.of( ! readOnly ),
					EditorView.updateListener.of( ( update ) => {
						if ( update.docChanged && callbacks.current.onChange ) {
							callbacks.current.onChange(
								update.state.doc.toString()
							);
						}
					} ),
				],
			} ),
		} );
		return () => view.current.destroy();
		// The view is created once; later prop changes are applied below.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		view.current.dispatch( {
			effects: lang.current.reconfigure( language( type ) ),
		} );
	}, [ type ] );

	useEffect( () => {
		view.current.dispatch( {
			effects: error.current.reconfigure( errorHighlight( errorLine ) ),
		} );
	}, [ errorLine ] );

	useEffect( () => {
		const current = view.current.state.doc.toString();
		if ( value !== current ) {
			view.current.dispatch( {
				changes: { from: 0, to: current.length, insert: value },
			} );
		}
	}, [ value ] );

	return <div className="hksm-code" ref={ parent } />;
}
