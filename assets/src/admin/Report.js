import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, SelectControl, Spinner, TextControl, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data, { api, relative } from './api';
import IndexBar from './IndexBar';
import Drawer from './Drawer';

export default function Report() {
	const params = new URLSearchParams( window.location.search );
	const [ filter, setFilter ] = useState( params.get( 'filter' ) || 'all' );
	const [ type, setType ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ orderby, setOrderby ] = useState( 'inbound' );
	const [ order, setOrder ] = useState( 'ASC' );
	const [ page, setPage ] = useState( 1 );
	const [ rows, setRows ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ summary, setSummary ] = useState( { total: 0, orphans: 0, low: 0 } );
	const [ meta, setMeta ] = useState( { post_types: [] } );
	const [ loading, setLoading ] = useState( true );
	const [ open, setOpen ] = useState( params.get( 'post' ) ? parseInt( params.get( 'post' ), 10 ) : null );
	const [ tab, setTab ] = useState( params.get( 'tab' ) || 'report' );
	const [ audit, setAudit ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const perPage = 50;

	const load = useCallback( async () => {
		setLoading( true );
		try {
			const r = await api.get( '/report', { filter, post_type: type, search, orderby, order, page, per_page: perPage } );
			setRows( r.items );
			setTotal( r.total );
			setSummary( r.summary );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setLoading( false );
	}, [ filter, type, search, orderby, order, page ] );
	useEffect( () => {
		load();
	}, [ load ] );
	useEffect( () => {
		api.get( '/meta' ).then( setMeta );
		api.get( '/audit' ).then( setAudit );
	}, [] );

	const sort = ( key ) => {
		setOrder( orderby === key && order === 'ASC' ? 'DESC' : 'ASC' );
		setOrderby( key );
	};
	const runAudit = async () => {
		setAudit( null );
		setAudit( await api.post( '/audit' ) );
	};
	const pages = Math.max( 1, Math.ceil( total / perPage ) );
	const chip = ( key, label, count ) => (
		<button type="button" className={ 'anchormender-chip' + ( filter === key ? ' is-active' : '' ) } onClick={ () => { setFilter( key ); setPage( 1 ); } }>
			<strong>{ count }</strong> { label }
		</button>
	);

	return (
		<div className="anchormender-app">
			<div className="anchormender-header">
				<h1>{ __( 'Internal links', 'anchormender' ) }</h1>
				<div className="anchormender-header__actions">
					<Button variant="secondary" href={ api.exportUrl( { filter, post_type: type, search } ) }>{ __( 'Export CSV', 'anchormender' ) }</Button>
					<Button variant="secondary" href={ data.bulkUrl }>{ __( 'Bulk linking', 'anchormender' ) }</Button>
					{ data.canManage && <Button variant="tertiary" href={ data.settingsUrl }>{ __( 'Settings', 'anchormender' ) }</Button> }
				</div>
			</div>
			<IndexBar onDone={ load } />
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<nav className="anchormender-tabsbar">
				<button type="button" className={ tab === 'report' ? 'is-active' : '' } onClick={ () => setTab( 'report' ) }>{ __( 'Report', 'anchormender' ) }</button>
				<button type="button" className={ tab === 'audit' ? 'is-active' : '' } onClick={ () => setTab( 'audit' ) }>{ __( 'Link audit', 'anchormender' ) }{ audit && ( audit.broken.length + audit.generic.length + audit.over_optimised.length + audit.noindex.length ) > 0 && <span className="anchormender-count">{ audit.broken.length + audit.generic.length + audit.over_optimised.length + audit.noindex.length }</span> }</button>
			</nav>

			{ tab === 'report' && (
				<>
					<div className="anchormender-chips">
						{ chip( 'all', __( 'posts', 'anchormender' ), summary.total ) }
						{ chip( 'orphans', __( 'orphans', 'anchormender' ), summary.orphans ) }
						{ chip( 'low', __( 'fewer than 2 inbound', 'anchormender' ), summary.low ) }
					</div>
					<div className="anchormender-toolbar">
						<TextControl placeholder={ __( 'Search titles…', 'anchormender' ) } value={ search } onChange={ ( v ) => { setSearch( v ); setPage( 1 ); } } __nextHasNoMarginBottom />
						<SelectControl value={ type } onChange={ ( v ) => { setType( v ); setPage( 1 ); } } options={ [ { label: __( 'All types', 'anchormender' ), value: '' }, ...meta.post_types.map( ( t ) => ( { label: t.label, value: t.slug } ) ) ] } __nextHasNoMarginBottom />
					</div>
					<table className="anchormender-table">
						<thead>
							<tr>
								{ [ [ 'title', __( 'Title', 'anchormender' ) ], [ 'post_type', __( 'Type', 'anchormender' ) ], [ 'inbound', __( 'Inbound', 'anchormender' ) ], [ 'outbound', __( 'Outbound', 'anchormender' ) ], [ 'modified', __( 'Modified', 'anchormender' ) ] ].map( ( [ k, l ] ) => (
									<th key={ k }><button type="button" className={ 'anchormender-sort' + ( orderby === k ? ' is-active is-' + order.toLowerCase() : '' ) } onClick={ () => sort( k ) }>{ l }</button></th>
								) ) }
								<th />
							</tr>
						</thead>
						<tbody>
							{ loading && rows.length === 0 && <tr><td colSpan="6"><Spinner /></td></tr> }
							{ ! loading && rows.length === 0 && <tr><td colSpan="6" className="anchormender-empty-cell">{ summary.total === 0 ? __( 'Nothing indexed yet. Build the index above.', 'anchormender' ) : __( 'No posts match.', 'anchormender' ) }</td></tr> }
							{ rows.map( ( r ) => (
								<tr key={ r.post_id }>
									<td><button type="button" className="anchormender-link" onClick={ () => setOpen( r.post_id ) }>{ r.title || __( '(no title)', 'anchormender' ) }</button></td>
									<td>{ r.post_type }</td>
									<td>{ r.orphan ? <span className="anchormender-pill anchormender-pill--warn">{ __( 'orphan', 'anchormender' ) }</span> : r.inbound }</td>
									<td>{ r.outbound }</td>
									<td>{ relative( r.modified ) }</td>
									<td className="anchormender-actions"><Button size="small" variant="secondary" onClick={ () => setOpen( r.post_id ) }>{ r.orphan ? __( 'Fix', 'anchormender' ) : __( 'Details', 'anchormender' ) }</Button></td>
								</tr>
							) ) }
						</tbody>
					</table>
					<div className="anchormender-pagination">
						<span>{ sprintf( __( '%d posts', 'anchormender' ), total ) }</span>
						<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>‹</Button>
						<span>{ page } / { pages }</span>
						<Button variant="secondary" disabled={ page >= pages } onClick={ () => setPage( page + 1 ) }>›</Button>
					</div>
				</>
			) }

			{ tab === 'audit' && (
				<div className="anchormender-card">
					<div className="anchormender-card__head">
						<h2>{ __( 'Existing-link audit', 'anchormender' ) }</h2>
						<Button variant="primary" onClick={ runAudit }>{ __( 'Run audit now', 'anchormender' ) }</Button>
					</div>
					{ ! audit && <Spinner /> }
					{ audit && (
						<>
							<p className="anchormender-muted">{ audit.ran_at ? sprintf( __( 'Last run %s. Also runs weekly.', 'anchormender' ), new Date( audit.ran_at * 1000 ).toLocaleString() ) : __( 'Not run yet.', 'anchormender' ) }</p>
							<h3>{ sprintf( __( 'Links to posts that are no longer published (%d)', 'anchormender' ), audit.broken.length ) }</h3>
							<ul className="anchormender-list">{ audit.broken.map( ( b, i ) => <li key={ i }><a href={ b.edit_link }>{ b.source_title }</a> → <em>{ b.target_title || '#' + b.target_id }</em> <span className="anchormender-pill anchormender-pill--bad">{ b.problem }</span> <span className="anchormender-muted">“{ b.anchor }”</span></li> ) }</ul>
							<h3>{ sprintf( __( 'Generic anchor text (%d)', 'anchormender' ), audit.generic.length ) }</h3>
							<ul className="anchormender-list">{ audit.generic.map( ( g, i ) => <li key={ i }><a href={ g.edit_link }>{ g.source_title }</a>: <code>{ g.anchor }</code> { g.suggestion && <span className="anchormender-muted">→ { __( 'try', 'anchormender' ) } “{ g.suggestion }”</span> }</li> ) }</ul>
							<h3>{ sprintf( __( 'Over-optimised anchors (%d)', 'anchormender' ), audit.over_optimised.length ) }</h3>
							<ul className="anchormender-list">{ audit.over_optimised.map( ( o ) => <li key={ o.target_id }>{ o.title }: <code>{ o.anchor }</code> { sprintf( __( 'used for %1$d%% of %2$d inbound links', 'anchormender' ), o.share, o.inbound ) }</li> ) }</ul>
							<h3>{ sprintf( __( 'Links to noindex posts (%d)', 'anchormender' ), audit.noindex.length ) }</h3>
							<ul className="anchormender-list">{ audit.noindex.map( ( n ) => <li key={ n.target_id }>{ n.title } <span className="anchormender-muted">{ sprintf( __( '%d inbound', 'anchormender' ), n.inbound ) }</span></li> ) }</ul>
						</>
					) }
				</div>
			) }

			{ open && <Drawer postId={ open } onClose={ () => setOpen( null ) } onChange={ load } /> }
		</div>
	);
}
