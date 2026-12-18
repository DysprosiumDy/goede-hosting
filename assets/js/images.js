/**
 * Goede Hosting > Afbeeldingen: runs the batches (make or remove WebP copies) until nothing is left,
 * then reloads the page for the new numbers.
 */
( function () {
	const text = window.goedeHostingImages || {};
	const progress = document.getElementById( 'gh-images-progress' );
	const buttons = document.querySelectorAll( '[data-gh-images]' );

	function run( action ) {
		return wp.apiFetch( {
			path: '/goede-hosting/v1/images/batch',
			method: 'POST',
			data: { action },
		} ).then( ( result ) => {
			( result.errors || [] ).forEach( ( message ) => {
				const line = document.createElement( 'div' );
				line.className = 'description';
				line.textContent = message;
				progress.after( line );
			} );
			if ( result.left > 0 && result.handled > 0 ) {
				progress.textContent = ( text.busy || '' ).replace( '%d', result.left );
				return run( action );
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
			buttons.forEach( ( b ) => ( b.disabled = true ) );
			progress.textContent = ( text.busy || '' ).replace( '%d', '…' );
			run( action ).catch( ( error ) => {
				progress.textContent = ( text.failed || '' ) + ' ' + ( error && error.message ? error.message : '' );
				buttons.forEach( ( b ) => ( b.disabled = false ) );
			} );
		} );
	} );
} )();
