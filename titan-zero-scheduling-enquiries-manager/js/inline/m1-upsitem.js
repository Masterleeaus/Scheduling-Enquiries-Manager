/*
 * Scheduling & Enquiries Manager - booking list "Update Status" button.
 * Replaces the inline onclick handler that used to be printed by
 * TZSEM_Main_Class::filter_list(). Settings come from wp_localize_script()
 * as the tzsemUpsItem object (page, anonce, cal).
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '.tzsem-ups-item' ) : null;
		if ( ! button ) {
			return;
		}

		var cfg = window.tzsemUpsItem || {};
		var id = button.getAttribute( 'data-tzsem-id' ) || '';
		var item = button.getAttribute( 'data-tzsem-item' ) || '';
		var select = document.getElementById( 'sb' + id + '_' + item );
		if ( ! select || select.selectedIndex < 0 ) {
			return;
		}

		var status = select.options[ select.selectedIndex ].value;
		document.location = 'admin.php?page=' + encodeURIComponent( cfg.page || '' ) +
			'&anonce=' + encodeURIComponent( cfg.anonce || '' ) +
			'&cal=' + encodeURIComponent( cfg.cal || '' ) +
			'&list=1&ud=' + encodeURIComponent( id ) +
			'&status=' + encodeURIComponent( status ) +
			'&udidx=' + ( parseInt( item, 10 ) - 1 ) +
			'&or=shlist&r=' + Math.random();
	} );
}() );
