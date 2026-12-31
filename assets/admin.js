( function () {
	var form = document.getElementById( 'fflite-check-form' );
	if ( ! form || ! window.ffliteCheck ) {
		return;
	}
	var out = document.getElementById( 'fflite-check-out' );
	var button = document.getElementById( 'fflite-check-run' );
	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var body = new FormData();
		body.append( 'action', 'fflite_check' );
		body.append( '_ajax_nonce', window.ffliteCheck.nonce );
		body.append( 'url', document.getElementById( 'fflite-check-url' ).value );
		button.disabled = true;
		out.classList.add( 'fflite-busy' );
		out.insertAdjacentHTML( 'afterbegin', '<p class="fflite-running"><span class="spinner is-active" style="float:none;margin:0 6px 0 0"></span></p>' );
		out.querySelector( '.fflite-running' ).appendChild( document.createTextNode( window.ffliteCheck.running ) );
		fetch( window.ffliteCheck.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( r ) {
				if ( r && r.success ) {
					out.innerHTML = r.data.html;
				} else {
					var p = document.createElement( 'p' );
					p.className = 'notice notice-error inline';
					p.textContent = ( r && r.data && r.data.message ) || window.ffliteCheck.failed;
					out.innerHTML = '';
					out.appendChild( p );
				}
			} )
			.catch( function () {
				out.textContent = window.ffliteCheck.failed;
			} )
			.finally( function () {
				button.disabled = false;
				out.classList.remove( 'fflite-busy' );
			} );
	} );
} )();
