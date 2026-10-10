import { createRoot, render } from '@wordpress/element';
import Report from './Report';
import Bulk from './Bulk';
import Settings from './Settings';

const mount = document.getElementById( 'anchormender-app' );
if ( mount ) {
	const screen = mount.dataset.screen;
	const App = screen === 'bulk' ? Bulk : screen === 'settings' ? Settings : Report;
	if ( createRoot ) {
		createRoot( mount ).render( <App /> );
	} else {
		render( <App />, mount );
	}
}
