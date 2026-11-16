/* global jQuery, ohbpAdmin */
( function ( $ ) {
	'use strict';

	var cfg = window.ohbpAdmin || {};
	var rowSeq = 0;

	/* ---------------- numbers & money ---------------- */

	function num( v ) {
		if ( v === undefined || v === null ) {
			return 0;
		}
		v = String( v ).trim();
		if ( cfg.money && cfg.money.decSep && cfg.money.decSep !== '.' ) {
			v = v.split( cfg.money.thouSep || ' ' ).join( '' ).replace( cfg.money.decSep, '.' );
		} else {
			v = v.replace( /,/g, '' );
		}
		var n = parseFloat( v );
		return isNaN( n ) ? 0 : n;
	}

	function money( n ) {
		var m = cfg.money || { symbol: '$', decimals: 2, decSep: '.', thouSep: ',', format: '%1$s%2$s' };
		var neg = n < 0;
		var fixed = Math.abs( n ).toFixed( m.decimals );
		var parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, m.thouSep );
		var amount = parts.join( m.decSep );
		var out = m.format.replace( '%1$s', m.symbol ).replace( '%2$s', amount ).replace( /&nbsp;/g, ' ' );
		return ( neg ? '-' : '' ) + out;
	}

	/* ---------------- pricing rule (mirrors OHBP_Pricing) ---------------- */

	function roundPrice( p, r ) {
		var eps = 0.000001;
		switch ( r ) {
			case 'up_1': return Math.ceil( p - eps );
			case 'up_5': return Math.ceil( ( p - eps ) / 5 ) * 5;
			case 'up_10': return Math.ceil( ( p - eps ) / 10 ) * 10;
			case 'up_25': return Math.ceil( ( p - eps ) / 25 ) * 25;
			case 'charm_99': return Math.ceil( p + 0.01 - eps ) - 0.01;
			case 'up_10_01': return Math.ceil( ( p + 0.01 - eps ) / 10 ) * 10 - 0.01;
			default: return Math.round( p * 100 ) / 100;
		}
	}

	function applyRule( cost, rule ) {
		var v = Math.max( 0, num( rule.value ) );
		var p;
		switch ( rule.mode ) {
			case 'markup': p = cost * ( 1 + v / 100 ); break;
			case 'margin': p = cost / ( 1 - Math.min( v, 99 ) / 100 ); break;
			case 'fixed': p = cost + v; break;
			default: return null;
		}
		return Math.max( 0, roundPrice( p, rule.rounding ) );
	}

	function readRule( $rule ) {
		return {
			mode: $rule.find( '.ohbp-rule-mode' ).val(),
			value: $rule.find( '.ohbp-rule-value' ).val(),
			rounding: $rule.find( '.ohbp-rule-rounding' ).val()
		};
	}

	function productRule() {
		var r = readRule( $( '#ohbp_product_data .ohbp-rule' ).first() );
		return ( ! r.mode || r.mode === 'inherit' ) ? cfg.defaultRule : r;
	}

	function effectiveRule( $scope ) {
		var r = readRule( $scope.find( '.ohbp-rule' ).first() );
		if ( r.mode && r.mode !== 'inherit' ) {
			return r;
		}
		return $scope.is( '[data-ohbp-scope="variation"]' ) ? productRule() : cfg.defaultRule;
	}

	/* ---------------- totals ---------------- */

	function linesTotal( $lines ) {
		var total = 0;
		$lines.find( 'tbody tr.ohbp-line' ).each( function () {
			var $r = $( this );
			var qty = num( $r.find( '.ohbp-qty' ).val() );
			var unit = $r.data( 'kind' ) === 'custom' ? num( $r.find( '.ohbp-unit-input' ).val() ) : num( $r.attr( 'data-unit' ) );
			var ext = qty * unit;
			total += ext;
			$r.find( '.ohbp-ext' ).text( money( ext ) );
		} );
		$lines.find( '.ohbp-lines-total' ).text( money( total ) );
		return total;
	}

	function sharedTotal() {
		var $l = $( '#ohbp_product_data .ohbp-lines' );
		return $l.length ? linesTotal( $l ) : 0;
	}

	function hasSharedLines() {
		return $( '#ohbp_product_data .ohbp-lines tbody tr.ohbp-line' ).length > 0;
	}

	function updateSummary( $scope ) {
		var own = linesTotal( $scope.find( '.ohbp-lines' ).first() );
		var isVar = $scope.is( '[data-ohbp-scope="variation"]' );
		var ownCount = $scope.find( '.ohbp-lines tbody tr.ohbp-line' ).length;
		var cost = isVar ? own + sharedTotal() : own;
		var isAssembly = ownCount > 0 || ( isVar && hasSharedLines() );
		var $sum = $scope.find( '.ohbp-summary' ).first();
		var rule = effectiveRule( $scope );

		$scope.find( '.ohbp-rule' ).each( function () {
			var mode = $( this ).find( '.ohbp-rule-mode' ).val();
			$( this ).find( '.ohbp-rule-detail' ).toggle( mode !== 'inherit' && mode !== 'manual' );
		} );

		if ( isVar ) {
			var $badge = $scope.find( '.ohbp-variation-badge' );
			$badge.text( isAssembly ? money( cost ) : '' );
		}

		if ( ! $sum.length ) {
			return;
		}
		if ( ! isAssembly ) {
			$sum.find( '.ohbp-sum-cost, .ohbp-sum-price' ).text( '—' );
			$sum.find( '.ohbp-sum-rule, .ohbp-sum-margin' ).text( '' );
			return;
		}

		var price = applyRule( cost, rule );
		$sum.find( '.ohbp-sum-cost' ).text( money( cost ) );
		if ( price === null ) {
			$sum.find( '.ohbp-sum-price' ).text( '—' );
			$sum.find( '.ohbp-sum-rule' ).text( ( cfg.i18n || {} ).manual || '' );
		} else {
			$sum.find( '.ohbp-sum-price' ).text( money( price ) );
			var pm = price > 0 ? ( ( price - cost ) / price * 100 ) : 0;
			$sum.find( '.ohbp-sum-rule' ).text( pm.toFixed( 1 ) + '% ' + ( cfg.i18n || {} ).margin );
		}

		var current = $sum.data( 'current' );
		var $m = $sum.find( '.ohbp-sum-margin' ).removeClass( 'ohbp-warn' );
		if ( current !== '' && current !== undefined ) {
			var c = num( current );
			if ( c < cost ) {
				$m.text( ( cfg.i18n || {} ).belowCost ).addClass( 'ohbp-warn' );
			} else if ( c > 0 ) {
				$m.text( ( ( c - cost ) / c * 100 ).toFixed( 1 ) + '% ' + ( cfg.i18n || {} ).margin );
			}
		}
	}

	function refreshAll() {
		updateSummary( $( '#ohbp_product_data' ) );
		$( '.ohbp-variation' ).each( function () {
			updateSummary( $( this ) );
		} );
	}

	/* ---------------- rows ---------------- */

	function nextIndex() {
		rowSeq += 1;
		return 'n' + Date.now().toString( 36 ) + rowSeq;
	}

	function componentRow( prefix ) {
		var name = prefix + '[lines][' + nextIndex() + ']';
		return $(
			'<tr class="ohbp-line" data-kind="component" data-unit="0">' +
				'<td class="ohbp-col-handle"><span class="ohbp-handle" aria-hidden="true">⋮⋮</span></td>' +
				'<td class="ohbp-col-item"><select class="ohbp-component-search" style="width:100%"></select><div class="ohbp-line-meta"></div></td>' +
				'<td class="ohbp-col-qty"><input type="text" class="ohbp-qty wc_input_decimal" value="1" /></td>' +
				'<td class="ohbp-col-unit"><span class="ohbp-unit-display">—</span></td>' +
				'<td class="ohbp-col-ext ohbp-ext"></td>' +
				'<td class="ohbp-col-remove"><button type="button" class="ohbp-remove" aria-label="Remove line">×</button></td>' +
			'</tr>'
		).each( function () {
			$( this ).find( 'select' ).attr( 'name', name + '[component_id]' );
			$( this ).find( '.ohbp-qty' ).attr( 'name', name + '[qty]' );
		} );
	}

	function customRow( prefix ) {
		var name = prefix + '[lines][' + nextIndex() + ']';
		var $r = $(
			'<tr class="ohbp-line" data-kind="custom">' +
				'<td class="ohbp-col-handle"><span class="ohbp-handle" aria-hidden="true">⋮⋮</span></td>' +
				'<td class="ohbp-col-item"><input type="text" class="ohbp-label" /></td>' +
				'<td class="ohbp-col-qty"><input type="text" class="ohbp-qty wc_input_decimal" value="1" /></td>' +
				'<td class="ohbp-col-unit"><input type="text" class="ohbp-unit-input wc_input_price" value="0" /></td>' +
				'<td class="ohbp-col-ext ohbp-ext"></td>' +
				'<td class="ohbp-col-remove"><button type="button" class="ohbp-remove" aria-label="Remove line">×</button></td>' +
			'</tr>'
		);
		$r.find( '.ohbp-label' ).attr( { name: name + '[label]', placeholder: 'Labor, packaging, freight…' } );
		$r.find( '.ohbp-qty' ).attr( 'name', name + '[qty]' );
		$r.find( '.ohbp-unit-input' ).attr( 'name', name + '[unit_cost]' );
		return $r;
	}

	function esc( s ) {
		return $( '<div/>' ).text( s || '' ).html();
	}

	function renderMeta( $row, item ) {
		var html = '';
		if ( item.attributes ) {
			html += '<span class="ohbp-attrs">' + esc( item.attributes ) + '</span>';
		}
		html += '<span class="ohbp-sku">' + esc( item.sku ? 'SKU ' + item.sku : '#' + item.id ) + '</span>';
		if ( item.assembly ) {
			html += '<span class="ohbp-tag">' + esc( ( cfg.i18n || {} ).subAsm ) + '</span>';
		}
		if ( item.edit_url ) {
			html += '<a href="' + esc( item.edit_url ) + '" target="_blank" rel="noopener">edit</a>';
		}
		$row.find( '.ohbp-line-meta' ).html( html );
		$row.attr( 'data-unit', item.unit === null || item.unit === undefined ? 0 : item.unit );
		$row.find( '.ohbp-unit-display' ).html(
			item.unit === null || item.unit === undefined ? '<em class="ohbp-warn">' + esc( ( cfg.i18n || {} ).noCost ) + '</em>' : esc( money( item.unit ) )
		);
	}

	function initSearch( $ctx ) {
		$ctx.find( 'select.ohbp-component-search' ).not( '.select2-hidden-accessible' ).each( function () {
			var $sel = $( this );
			var exclude = $sel.closest( '.ohbp-lines' ).data( 'exclude' );
			$sel.selectWoo( {
				placeholder: ( cfg.i18n || {} ).search,
				minimumInputLength: 2,
				allowClear: false,
				ajax: {
					url: cfg.ajaxUrl,
					dataType: 'json',
					delay: 250,
					data: function ( params ) {
						return { action: 'ohbp_search_components', security: cfg.nonce, term: params.term, exclude: exclude };
					},
					processResults: function ( data ) {
						return { results: Array.isArray( data ) ? data : [] };
					},
					cache: true
				},
				templateResult: function ( item ) {
					if ( item.loading || ! item.id || item.name === undefined ) {
						return item.text;
					}
					var $o = $( '<div class="ohbp-opt"/>' );
					$o.append( $( '<div class="ohbp-opt-name"/>' ).text( item.name ) );
					var sub = [];
					if ( item.attributes ) {
						sub.push( item.attributes );
					}
					sub.push( item.sku ? 'SKU ' + item.sku : '#' + item.id );
					sub.push( item.unit === null ? ( cfg.i18n || {} ).noCost : money( item.unit ) );
					if ( item.assembly ) {
						sub.push( ( cfg.i18n || {} ).subAsm );
					}
					$o.append( $( '<div class="ohbp-opt-sub"/>' ).text( sub.join( ' · ' ) ) );
					return $o;
				},
				templateSelection: function ( item ) {
					return item.text;
				}
			} ).on( 'select2:select', function ( e ) {
				var $row = $( this ).closest( 'tr' );
				renderMeta( $row, e.params.data );
				changed( $row );
			} );
		} );

		$ctx.find( '.ohbp-lines tbody' ).each( function () {
			var $tb = $( this );
			if ( $tb.data( 'ohbpSortable' ) ) {
				return;
			}
			$tb.data( 'ohbpSortable', true ).sortable( {
				handle: '.ohbp-handle',
				axis: 'y',
				update: function () {
					changed( $tb );
				}
			} );
		} );
	}

	function markVariationDirty( $el ) {
		var $v = $el.closest( '.woocommerce_variation' );
		if ( $v.length ) {
			$v.addClass( 'variation-needs-update' );
			$( 'button.cancel-variation-changes, button.save-variation-changes' ).prop( 'disabled', false );
			$( '#variable_product_options' ).trigger( 'woocommerce_variations_input_changed' );
		}
	}

	function changed( $el ) {
		markVariationDirty( $el );
		refreshAll();
	}

	/* ---------------- events ---------------- */

	$( document.body )
		.on( 'click', '.ohbp-add-component', function () {
			var $lines = $( this ).closest( '.ohbp-lines' );
			var $row = componentRow( $lines.data( 'prefix' ) );
			$lines.find( 'tbody' ).append( $row );
			initSearch( $lines );
			$row.find( 'select' ).selectWoo( 'open' );
			changed( $lines );
		} )
		.on( 'click', '.ohbp-add-custom', function () {
			var $lines = $( this ).closest( '.ohbp-lines' );
			var $row = customRow( $lines.data( 'prefix' ) );
			$lines.find( 'tbody' ).append( $row );
			$row.find( '.ohbp-label' ).trigger( 'focus' );
			changed( $lines );
		} )
		.on( 'click', '.ohbp-remove', function () {
			var $lines = $( this ).closest( '.ohbp-lines' );
			$( this ).closest( 'tr' ).remove();
			changed( $lines );
		} )
		.on( 'input change', '.ohbp-qty, .ohbp-unit-input, .ohbp-label, .ohbp-rule-mode, .ohbp-rule-value, .ohbp-rule-rounding', function () {
			changed( $( this ) );
		} )
		.on( 'click', '.ohbp-variation-toggle button', function () {
			var $v = $( this ).closest( '.ohbp-variation' ).toggleClass( 'is-open' );
			$( this ).attr( 'aria-expanded', $v.hasClass( 'is-open' ) ? 'true' : 'false' );
		} );

	$( '#woocommerce-product-data' ).on( 'woocommerce_variations_loaded woocommerce_variations_added', function () {
		initSearch( $( '#variable_product_options' ) );
		refreshAll();
	} );

	$( function () {
		initSearch( $( '#ohbp_product_data' ) );
		refreshAll();
	} );
}( jQuery ) );
