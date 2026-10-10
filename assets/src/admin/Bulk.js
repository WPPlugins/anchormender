import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, SelectControl, Spinner, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data, { api, relative } from './api';
import IndexBar from './IndexBar';

export default function Bulk() {
	const [ step, setStep ] = useState( 1 );
	const [ mode, setMode ] = useState( 'from' );
	const [ filter, setFilter ] = useState( 'low' );
	const [ ids, setIds ] = useState( '' );
	const [ per, setPer ] = useState( 5 );
	const [ proposals, setProposals ] = useState( [] );
	const [ selected, setSelected ] = useState( {} );
	const [ anchors, setAnchors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ job, setJob ] = useState( null );
	const [ recent, setRecent ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const timer = useRef();

	useEffect( () => {
		api.get( '/bulk' ).then( setRecent );
	}, [] );
	useEffect( () => {
		if ( ! job || job.status === 'done' || job.status === 'undone' ) {
			return;
		}
		timer.current = setTimeout( async () => {
			try {
				setJob( await api.post( '/bulk/' + job.id + '/run' ) );
			} catch ( e ) {
				setError( e.message );
			}
		}, 1200 );
		return () => clearTimeout( timer.current );
	}, [ job ] );

	const propose = async () => {
		setBusy( true );
		setError( '' );
		try {
			const r = await api.post( '/bulk/propose', { mode, filter: ids.trim() ? '' : filter, source_ids: ids.split( /[\s,]+/ ).filter( Boolean ).map( Number ), per_source: per, limit: 50 } );
			setProposals( r.items );
			const sel = {};
			r.items.forEach( ( p, i ) => { sel[ i ] = ! p.generic; } );
			setSelected( sel );
			setAnchors( {} );
			setStep( 2 );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const apply = async () => {
		const items = proposals.filter( ( p, i ) => selected[ i ] ).map( ( p, i ) => ( { source_id: p.source_id, target_id: p.target_id, anchor: anchors[ proposals.indexOf( p ) ] ?? p.anchor, paragraph_hash: p.paragraph_hash } ) );
		if ( ! items.length ) {
			return;
		}
		setBusy( true );
		try {
			setJob( await api.post( '/bulk/apply', { items } ) );
			setStep( 3 );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const undo = async ( id ) => {
		setBusy( true );
		try {
			setJob( await api.post( '/bulk/' + id + '/undo' ) );
			setRecent( await api.get( '/bulk' ) );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const grouped = {};
	proposals.forEach( ( p, i ) => { ( grouped[ p.source_id ] = grouped[ p.source_id ] || { title: p.source_title, items: [] } ).items.push( [ i, p ] ); } );
	const count = Object.values( selected ).filter( Boolean ).length;

	return (
		<div className="anchormender-app">
			<div className="anchormender-header">
				<h1>{ __( 'Bulk internal linking', 'anchormender' ) }</h1>
				<div className="anchormender-header__actions"><Button variant="tertiary" href={ data.reportUrl }>{ __( 'Report', 'anchormender' ) }</Button></div>
			</div>
			<IndexBar />
			{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<ol className="anchormender-steps">
				<li className={ step === 1 ? 'is-active' : '' }>{ __( 'Choose posts', 'anchormender' ) }</li>
				<li className={ step === 2 ? 'is-active' : '' }>{ __( 'Review proposals', 'anchormender' ) }</li>
				<li className={ step === 3 ? 'is-active' : '' }>{ __( 'Apply', 'anchormender' ) }</li>
			</ol>

			{ step === 1 && (
				<div className="anchormender-card">
					<SelectControl label={ __( 'What to do', 'anchormender' ) } value={ mode } onChange={ setMode } options={ [ { label: __( 'Add outbound links from the selected posts', 'anchormender' ), value: 'from' }, { label: __( 'Add inbound links to the selected posts (fix orphans)', 'anchormender' ), value: 'to' } ] } __nextHasNoMarginBottom />
					<SelectControl label={ __( 'Select posts', 'anchormender' ) } value={ filter } onChange={ setFilter } options={ [ { label: __( 'Posts with fewer than 2 inbound links (first 50)', 'anchormender' ), value: 'low' }, { label: __( 'Orphans only (first 50)', 'anchormender' ), value: 'orphans' }, { label: __( 'All indexed posts (first 50)', 'anchormender' ), value: 'all' } ] } help={ __( 'Each batch takes up to 50 posts, fewest inbound links first.', 'anchormender' ) } __nextHasNoMarginBottom />
					<TextControl label={ __( 'Or specific post IDs (comma separated, up to 50; overrides the filter)', 'anchormender' ) } value={ ids } onChange={ setIds } __nextHasNoMarginBottom />
					<TextControl type="number" label={ __( 'Max proposals per post', 'anchormender' ) } value={ per } onChange={ ( v ) => setPer( Math.max( 1, Math.min( 20, parseInt( v, 10 ) || 1 ) ) ) } __nextHasNoMarginBottom />
					<p><Button variant="primary" disabled={ busy } onClick={ propose }>{ busy ? __( 'Finding links…', 'anchormender' ) : __( 'Propose links', 'anchormender' ) }</Button></p>
					{ recent.length > 0 && (
						<>
							<h3>{ __( 'Recent batches', 'anchormender' ) }</h3>
							<ul className="anchormender-list">{ recent.map( ( j ) => <li key={ j.id }>#{ j.id } · { j.status } · { sprintf( __( '%1$d of %2$d links', 'anchormender' ), j.done, j.total ) } · { relative( j.created_at ) } { j.status === 'done' && <Button variant="link" isDestructive onClick={ () => undo( j.id ) }>{ __( 'Undo', 'anchormender' ) }</Button> }</li> ) }</ul>
						</>
					) }
				</div>
			) }

			{ step === 2 && (
				<div className="anchormender-card">
					<div className="anchormender-card__head">
						<h2>{ sprintf( __( '%1$d proposals in %2$d posts', 'anchormender' ), proposals.length, Object.keys( grouped ).length ) }</h2>
						<div>
							<Button variant="tertiary" onClick={ () => setStep( 1 ) }>{ __( 'Back', 'anchormender' ) }</Button>
							<Button variant="primary" disabled={ busy || ! count } onClick={ apply }>{ sprintf( __( 'Apply %d links', 'anchormender' ), count ) }</Button>
						</div>
					</div>
					{ proposals.length === 0 && <p className="anchormender-muted">{ __( 'No proposals. Try another selection or rebuild the index.', 'anchormender' ) }</p> }
					{ Object.entries( grouped ).map( ( [ sid, g ] ) => (
						<div key={ sid } className="anchormender-group">
							<h3>{ g.title } <span className="anchormender-muted">#{ sid }</span></h3>
							{ g.items.map( ( [ i, p ] ) => (
								<div key={ i } className={ 'anchormender-proposal' + ( selected[ i ] ? ' is-selected' : '' ) }>
									<CheckboxControl checked={ !! selected[ i ] } onChange={ ( v ) => setSelected( ( s ) => ( { ...s, [ i ]: v } ) ) } label={ <span>→ <strong>{ p.target_title }</strong> <span className="anchormender-score">{ p.score }%</span></span> } __nextHasNoMarginBottom />
									<blockquote>{ p.sentence }</blockquote>
									<div className="anchormender-proposal__anchor">
										<TextControl value={ anchors[ i ] ?? p.anchor } onChange={ ( v ) => setAnchors( ( a ) => ( { ...a, [ i ]: v } ) ) } __nextHasNoMarginBottom />
										{ p.generic && <span className="anchormender-pill anchormender-pill--warn">{ __( 'generic anchor', 'anchormender' ) }</span> }
									</div>
								</div>
							) ) }
						</div>
					) ) }
				</div>
			) }

			{ step === 3 && job && (
				<div className="anchormender-card">
					<h2>{ job.status === 'done' ? __( 'Done', 'anchormender' ) : job.status === 'undone' ? __( 'Undone', 'anchormender' ) : __( 'Applying…', 'anchormender' ) }</h2>
					<div className="anchormender-progress"><span style={ { width: ( job.total ? Math.round( ( job.done / job.total ) * 100 ) : 0 ) + '%' } } /></div>
					<p className="anchormender-muted">{ sprintf( __( '%1$d of %2$d links processed. Each changed post is saved; a revision is saved when the post type supports revisions.', 'anchormender' ), job.done, job.total ) }</p>
					{ job.status !== 'running' && job.status !== 'pending' && (
						<ul className="anchormender-list">
							{ job.results.map( ( r, i ) => <li key={ i }>{ r.source_title } → { r.target_title }: { r.ok && ! r.undone && r.undo_error ? <span className="anchormender-pill anchormender-pill--bad">{ r.undo_error }</span> : r.ok ? <span className="anchormender-pill anchormender-pill--ok">{ r.undone ? __( 'undone', 'anchormender' ) : __( 'linked', 'anchormender' ) }</span> : <span className="anchormender-pill anchormender-pill--bad">{ r.error }</span> }</li> ) }
						</ul>
					) }
					{ job.status === 'done' && <p><Button variant="secondary" isDestructive disabled={ busy } onClick={ () => undo( job.id ) }>{ __( 'Undo this batch', 'anchormender' ) }</Button> <Button variant="tertiary" onClick={ () => { setStep( 1 ); setJob( null ); api.get( '/bulk' ).then( setRecent ); } }>{ __( 'Start another', 'anchormender' ) }</Button></p> }
				</div>
			) }
		</div>
	);
}
