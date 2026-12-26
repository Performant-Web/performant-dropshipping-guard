( function () {
	var cfg = window.perfguardAnalytics;
	var wp = window.wp || {};
	var wc = window.wc || {};
	if ( ! cfg || ! wp.hooks || ! wp.element || ! wp.apiFetch || ! wc.components || ! wc.date ) {
		return;
	}
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var el = wp.element.createElement;
	var C = wc.components;
	var TEXT = 'performant-dropshipping-guard';
	var FORMAT = 'YYYY-MM-DD';

	function range( query ) {
		var settings = window.wcSettings || {};
		var fallback = settings.woocommerce_default_date_range || 'period=month&compare=previous_year';
		var dates = wc.date.getCurrentDates( query, fallback ).primary;
		return { after: dates.after.format( FORMAT ), before: dates.before.format( FORMAT ) };
	}

	function errorText( e ) {
		if ( e && 'perfguard_range_too_large' === e.code ) {
			return __( 'Choose a shorter range (92 days or 5,000 orders at most).', TEXT );
		}
		return e && e.message ? e.message : __( 'Could not reach the site. Try again.', TEXT );
	}

	function useReport( after, before ) {
		var state = wp.element.useState( { loading: true, data: null, error: '' } );
		wp.element.useEffect( function () {
			var live = true;
			state[ 1 ]( { loading: true, data: null, error: '' } );
			wp.apiFetch( { path: cfg.path + '?after=' + after + '&before=' + before } ).then(
				function ( data ) {
					if ( live ) {
						state[ 1 ]( { loading: false, data: data, error: '' } );
					}
				},
				function ( e ) {
					if ( live ) {
						state[ 1 ]( { loading: false, data: null, error: errorText( e ) } );
					}
				}
			);
			return function () {
				live = false;
			};
		}, [ after, before ] );
		return state[ 0 ];
	}

	function amount( value, currency ) {
		return value + ' ' + currency;
	}

	function percent( value ) {
		return null === value ? '–' : value + '%';
	}

	function summary( data ) {
		var t = data.totals;
		var cur = data.currency;
		var items = [
			[ __( 'Checked orders', TEXT ), String( t.checked ) ],
			[ __( 'Flagged orders', TEXT ), String( t.flagged ) ],
			[ __( 'Revenue', TEXT ), amount( t.revenue, cur ) ],
			[ __( 'Cost', TEXT ), amount( t.cost, cur ) ],
			[ __( 'Margin', TEXT ), amount( t.margin, cur ) ],
			[ __( 'Margin %', TEXT ), percent( t.margin_pct ) ]
		];
		// WooCommerce's SummaryList is a role="menu" of chart switchers; these figures switch nothing, and a
		// menu without menuitems is an axe violation. A plain list, in the admin's own text colours.
		return el(
			'ul',
			{ className: 'perfguard-summary', style: { display: 'flex', flexWrap: 'wrap', gap: '16px', listStyle: 'none', margin: '0 0 24px', padding: 0 } },
			items.map( function ( i ) {
				return el(
					'li',
					{ key: i[ 0 ], style: { margin: 0, padding: '12px 16px', background: '#fff', border: '1px solid #dcdcde', minWidth: '140px' } },
					el( 'span', { style: { display: 'block' } }, i[ 0 ] ),
					el( 'strong', { style: { display: 'block', fontSize: '20px', marginTop: '4px' } }, i[ 1 ] )
				);
			} )
		);
	}

	function table( data ) {
		var cur = data.currency;
		var headers = [
			{ key: 'date', label: __( 'Date', TEXT ), isLeftAligned: true },
			{ key: 'checked', label: __( 'Checked orders', TEXT ), isNumeric: true },
			{ key: 'flagged', label: __( 'Flagged orders', TEXT ), isNumeric: true },
			{ key: 'revenue', label: __( 'Revenue', TEXT ), isNumeric: true },
			{ key: 'cost', label: __( 'Cost', TEXT ), isNumeric: true },
			{ key: 'margin', label: __( 'Margin', TEXT ), isNumeric: true },
			{ key: 'margin_pct', label: __( 'Margin %', TEXT ), isNumeric: true }
		];
		var rows = data.days.map( function ( d ) {
			return [
				{ display: d.date, value: d.date },
				{ display: String( d.checked ), value: d.checked },
				{ display: String( d.flagged ), value: d.flagged },
				{ display: amount( d.revenue, cur ), value: d.revenue },
				{ display: amount( d.cost, cur ), value: d.cost },
				{ display: amount( d.margin, cur ), value: d.margin },
				{ display: percent( d.margin_pct ), value: d.margin_pct }
			];
		} );
		return el( C.TableCard, {
			title: __( 'Margin by day', TEXT ),
			headers: headers,
			rows: rows,
			rowsPerPage: rows.length || 1,
			totalRows: rows.length,
			query: {},
			onQueryChange: function () {
				return function () {};
			}
		} );
	}

	function body( report, data ) {
		var parts = [];
		if ( report.error ) {
			return el( 'div', { className: 'notice notice-error inline', role: 'alert' }, el( 'p', null, report.error ) );
		}
		if ( report.loading || ! report.data ) {
			return el( C.Spinner );
		}
		if ( data.notice ) {
			parts.push( el( 'div', { key: 'notice', className: 'notice notice-warning inline' }, el( 'p', null, data.notice ) ) );
		}
		if ( data.empty ) {
			parts.push( el( 'p', { key: 'empty' }, __( 'No checked order in this range.', TEXT ) ) );
			return el( wp.element.Fragment, null, parts );
		}
		parts.push( el( 'div', { key: 'sum' }, summary( data ) ) );
		if ( data.totals.not_checked_for_margin > 0 ) {
			parts.push( el( 'p', { key: 'nc' }, sprintf( /* translators: %d: number of orders */ __( 'Not checked for margin: %d', TEXT ), data.totals.not_checked_for_margin ) ) );
		}
		parts.push( el( 'div', { key: 'table' }, table( data ) ) );
		return el( wp.element.Fragment, null, parts );
	}

	function Report( props ) {
		var r = range( props.query || {} );
		var report = useReport( r.after, r.before );
		return el(
			wp.element.Fragment,
			null,
			el( C.ReportFilters, { query: props.query, path: props.path, report: cfg.report, filters: [] } ),
			el( 'div', { className: 'perfguard-analytics' }, body( report, report.data || {} ) )
		);
	}

	wp.hooks.addFilter( 'woocommerce_admin_reports_list', 'performant-dropshipping-guard', function ( reports ) {
		return reports.concat( [
			{
				report: cfg.report,
				title: __( 'Margin', TEXT ),
				component: Report,
				navArgs: { id: 'perfguard-analytics-margin' }
			}
		] );
	} );
}() );
