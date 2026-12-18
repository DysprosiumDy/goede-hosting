/**
 * Goede Hosting > Afbeeldingen: runs the batches (make, retry, redo or remove WebP copies) until nothing is left,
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
	let after = 0;
	let broken = ''; // The action whose last run stopped with an error: clicking it again goes on from there.

	function run( action ) {
		const data = { action };
		if ( 'retry' === action ) {
			data.skip = tried; // A retry tries each image once per run, also when it fails again.
		}
		if ( 'redo' === action ) {
			data.after = after;
		}
		return wp.apiFetch( {
			path: '/goede-hosting/v1/images/batch',
			method: 'POST',
			data,
		} ).then( ( result ) => {
			( result.errors || [] ).forEach( ( message ) => {
				const line = document.createElement( 'div' );
				line.className = 'description';
				line.textContent = message;
				progress.after( line );
				errors++;
			} );
			tried = tried.concat( result.ids || [] );
			after = result.last || after;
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
			const confirm = { remove: text.confirmRemove, redo: text.confirmRedo }[ action ];
			if ( confirm && ! window.confirm( confirm ) ) {
				return;
			}
			errors = 0;
			if ( broken !== action ) {
				tried = [];
				after = 0;
			}
			broken = '';
			buttons.forEach( ( b ) => ( b.disabled = true ) );
			progress.textContent = ( text.busy || '' ).replace( '%d', '…' );
			run( action ).catch( ( error ) => {
				broken = action;
				progress.textContent = ( text.failed || '' ) + ' ' + ( error && error.message ? error.message : '' ) + ' ' + ( text.stuck || '' );
				buttons.forEach( ( b ) => ( b.disabled = false ) );
			} );
		} );
	} );
} )();
