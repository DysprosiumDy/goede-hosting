/**
 * Goede Hosting > Afbeeldingen: runs the batches (make, retry or remove WebP copies) until nothing is left,
 * with a pause between batches so the server stays responsive. Reloads the page for the new numbers when
 * everything went well; when something failed, the messages stay on screen.
 */
( function () {
	const text = window.goedeHostingImages || {};
	const progress = document.getElementById( 'gh-images-progress' );
	const buttons = document.querySelectorAll( '[data-gh-images]' );
	const pause = () => new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
	let errors = 0;
	let tried = [];

	function run( action ) {
		return wp.apiFetch( {
			path: '/goede-hosting/v1/images/batch',
			method: 'POST',
			data: { action, skip: tried },
		} ).then( ( result ) => {
			( result.errors || [] ).forEach( ( message ) => {
				const line = document.createElement( 'div' );
				line.className = 'description';
				line.textContent = message;
				progress.after( line );
				errors++;
			} );
			// A retry tries each image once per run, also when it fails again.
			tried = tried.concat( result.ids || [] );
			if ( result.left > 0 && result.handled > 0 ) {
				progress.textContent = ( text.busy || '' ).replace( '%d', result.left );
				return pause().then( () => run( action ) );
			}
			if ( errors ) {
				progress.textContent = text.withErrors || '';
				return;
			}
			progress.textContent = text.done || '';
			window.location.reload();
		} );
	}

	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			const action = button.getAttribute( 'data-gh-images' );
			if ( 'remove' === action && ! window.confirm( text.confirmRemove ) ) {
				return;
			}
			errors = 0;
			tried = [];
			buttons.forEach( ( b ) => ( b.disabled = true ) );
			progress.textContent = ( text.busy || '' ).replace( '%d', '…' );
			run( action ).catch( ( error ) => {
				progress.textContent = ( text.failed || '' ) + ' ' + ( error && error.message ? error.message : '' );
				buttons.forEach( ( b ) => ( b.disabled = false ) );
			} );
		} );
	} );
} )();
