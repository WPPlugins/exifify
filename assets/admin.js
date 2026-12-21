jQuery(function ($) {
	var offset  = 0;
	var running = false;
	var total   = { removed: 0, skipped: 0, failed: 0 };
	var i18n    = exifify.i18n;

	// ---------------------------------------------------------------
	// Toggles: save immediately via AJAX
	// ---------------------------------------------------------------
	function bindToggle( cfg ) {
		var toggling = false;
		$( '#' + cfg.input ).on( 'change', function () {
			if ( toggling ) return;
			var on      = $( this ).is( ':checked' );
			var $label  = $( '#' + cfg.label );
			var $toggle = $( this );
			var $notice = $( '#' + cfg.notice );

			toggling = true;
			$label.text( i18n.toggleSaving );
			$notice.stop( true, true ).hide().text( '' );

			$.post( exifify.ajaxUrl, {
				action: 'exifify_toggle_option',
				nonce:  exifify.toggleNonce,
				option: cfg.option,
				value:  on ? '1' : '0',
			}, function ( res ) {
				if ( res.success ) {
					toggling = false;
					$label.text( on ? cfg.onText : cfg.offText );
					$notice.text( on ? cfg.savedText : ( cfg.savedTextOff || cfg.savedText ) ).stop( true, true ).fadeIn( 300 ).delay( 4000 ).fadeOut( 400 );
				} else {
					toggling = true;
					$toggle.prop( 'checked', ! on );
					toggling = false;
					$label.text( ! on ? cfg.onText : cfg.offText );
					$notice.text( i18n.toggleSaveFailed ).stop( true, true ).fadeIn( 300 ).delay( 2000 ).fadeOut( 400 );
				}
			} ).fail( function () {
				toggling = true;
				$toggle.prop( 'checked', ! on );
				toggling = false;
				$label.text( ! on ? cfg.onText : cfg.offText );
				$notice.text( i18n.networkError ).stop( true, true ).fadeIn( 300 ).delay( 2000 ).fadeOut( 400 );
			} );
		} );
	}

	bindToggle( {
		input:     'exifify-toggle',
		label:     'exifify-toggle-label',
		notice:    'exifify-toggle-notice',
		option:    'auto_remove',
		onText:    i18n.toggleOn,
		offText:   i18n.toggleOff,
		savedText: i18n.toggleSaved,
	} );

	bindToggle( {
		input:     'exifify-toggle-iptc',
		label:     'exifify-toggle-iptc-label',
		notice:    'exifify-toggle-iptc-notice',
		option:    'strip_iptc_xmp',
		onText:    i18n.iptcOn,
		offText:   i18n.iptcOff,
		savedText: i18n.iptcSaved,
		savedTextOff: i18n.iptcSavedOff,
	} );

	// ---------------------------------------------------------------
	// Scan & Clean: confirm dialog then start
	// ---------------------------------------------------------------
	$('#exifify-bulk-start').on('click', function () {
		if ( running ) return;
		$('#exifify-confirm-overlay').fadeIn(150);
	});

	$('#exifify-confirm-cancel').on('click', function () {
		$('#exifify-confirm-overlay').fadeOut(150);
	});

	$('#exifify-confirm-overlay').on('click', function (e) {
		if ( $(e.target).is('#exifify-confirm-overlay') ) $(this).fadeOut(150);
	});

	$('#exifify-confirm-ok').on('click', function () {
		$('#exifify-confirm-overlay').fadeOut(150);
		startScan();
	});

	function startScan() {
		running = true;
		offset  = 0;
		total   = { removed: 0, skipped: 0, failed: 0 };
		$('#exifify-bulk-start').prop('disabled', true).text( i18n.scanning );
		$('#exifify-bar').css('width', '0%');
		$('#exifify-bulk-label').text('');
		updateCards();
		processNext();
	}

	function processNext() {
		$.post(exifify.ajaxUrl, {
			action: 'exifify_bulk',
			nonce:  exifify.nonce,
			offset: offset,
		}, function (res) {
			if ( ! res.success ) {
				alert( res.data && res.data.message ? res.data.message : i18n.ajaxError );
				finish();
				return;
			}
			var d = res.data;
			total.removed += d.removed;
			total.skipped += d.skipped;
			total.failed  += d.failed;
			offset         = d.offset;
			updateCards( d.total_count );
			if ( ! d.finished ) {
				var pct = Math.min( 90, parseInt( $('#exifify-bar').css('width') || '0' ) + 8 );
				$('#exifify-bar').css('width', pct + '%');
				updateLabel(false);
				processNext();
			} else {
				$('#exifify-bar').css('width', '100%');
				updateLabel(true);
				finish();
			}
		}).fail(function () {
			alert( i18n.networkError );
			finish();
		});
	}

	function updateLabel( finished ) {
		var checked = total.removed + total.skipped + total.failed;
		var msg = finished
			? i18n.scanDone.replace( '%d', checked )
			: i18n.scanning + ' ' + i18n.scanProgress.replace( '%d', checked );
		$('#exifify-bulk-label').text(msg);
	}

	function updateCards( totalCount ) {
		$('#bye-bsc-removed').text(total.removed);
		$('#bye-bsc-skipped').text(total.skipped);
		$('#bye-bsc-failed').text(total.failed);
		if ( totalCount !== undefined ) {
			$('#exifify-total-count').text(totalCount.toLocaleString());
		}
	}

	function finish() {
		running = false;
		$('#exifify-bulk-start').prop('disabled', false).text( i18n.btnScan );
	}
});
