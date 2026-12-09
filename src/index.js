import { createRoot } from '@wordpress/element';
import App from './App';
import './style.scss';

const root = document.getElementById( 'hooksmith-root' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
