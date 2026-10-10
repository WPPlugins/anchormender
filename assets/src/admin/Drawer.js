import { useEffect, useState } from '@wordpress/element';
import { Button, Spinner, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api } from './api';

export default function Drawer( { postId, onClose, onChange } ) {
	const [ d, setD ] = useState( null );
	const [ sources, setSources ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ anchors, setAnchors ] = useState( {} );
	const [ done, setDone ] = useState( {} );

	const load = async () => {
		setD( null );
		setSources( null );
		try {
			setD( await api.get( '/report/' + postId ) );
			setSources( ( await api.get( '/report/' + postId + '/sources' ) ).items );
		} catch ( e ) {
			setError( e.message );
		}
	};
	useEffect( () => {
		load();
	}, [ postId ] );

	const insert = async ( s ) => {
		setBusy( true );
		try {
			await api.post( '/insert', { source_id: s.source_id, target_id: postId, anchor: anchors[ s.source_id ] ?? s.placement.anchor, paragraph_hash: s.placement.paragraph_hash } );
			setDone( ( x ) => ( { ...x, [ s.source_id ]: true } ) );
			setD( await api.get( '/report/' + postId ) );
			onChange && onChange();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const addThree = async () => {
		for ( const s of ( sources || [] ).filter( ( x ) => x.can_edit && x.placement.sentence && ! done[ x.source_id ] ).slice( 0, 3 ) ) {
			await insert( s );
		}
	};

	return (
		<div className="anchormender-drawer" role="dialog">
			<div className="anchormender-drawer__backdrop" onClick={ onClose } />
			<div className="anchormender-drawer__panel">
				<button type="button" className="anchormender-drawer__close" onClick={ onClose } aria-label={ __( 'Close', 'anchormender' ) }>×</button>
				{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
				{ ! d && ! error && <Spinner /> }
				{ d && (
					<>
						<h2>{ d.title }</h2>
						<p className="anchormender-muted"><a href={ d.permalink } target="_blank" rel="noreferrer">{ __( 'View', 'anchormender' ) }</a> · <a href={ d.edit_link }>{ __( 'Edit', 'anchormender' ) }</a>{ ! d.indexed && ' · ' + __( 'not indexed', 'anchormender' ) }</p>

						<h3>{ sprintf( __( 'Inbound links (%d)', 'anchormender' ), d.inbound.length ) }</h3>
						{ d.inbound.length === 0 && <p className="anchormender-muted">{ __( 'None — this post is an orphan.', 'anchormender' ) }</p> }
						<ul className="anchormender-list">{ d.inbound.map( ( l, i ) => <li key={ i }><a href={ l.edit_link }>{ l.post_title }</a> <span className="anchormender-muted">“{ l.anchor }”</span>{ l.added_by === 'anchormender' && <span className="anchormender-pill">{ __( 'Anchormender', 'anchormender' ) }</span> }</li> ) }</ul>

						<h3>{ sprintf( __( 'Suggested sources (%d)', 'anchormender' ), sources ? sources.length : 0 ) }</h3>
						<p className="anchormender-muted">{ __( 'Other posts on the same topic that could link here. Anchors are editable. Insert saves that post right away; a revision is saved when the post type supports revisions.', 'anchormender' ) }</p>
						{ ! sources && <Spinner /> }
						{ sources && sources.length > 0 && <p><Button variant="primary" disabled={ busy } onClick={ addThree }>{ __( 'Add 3 links to this orphan', 'anchormender' ) }</Button></p> }
						<ul className="anchormender-sources">
							{ ( sources || [] ).map( ( s ) => (
								<li key={ s.source_id } className={ done[ s.source_id ] ? 'is-done' : '' }>
									<div className="anchormender-sources__head"><a href={ s.edit_link }>{ s.title }</a><span className="anchormender-score">{ s.score }%</span></div>
									{ s.placement.sentence ? <blockquote>{ s.placement.sentence }</blockquote> : <p className="anchormender-muted">{ __( 'No matching sentence found — open the post to add a link by hand.', 'anchormender' ) }</p> }
									<div className="anchormender-sources__actions">
										<TextControl value={ anchors[ s.source_id ] ?? s.placement.anchor } onChange={ ( v ) => setAnchors( ( a ) => ( { ...a, [ s.source_id ]: v } ) ) } __nextHasNoMarginBottom />
										{ done[ s.source_id ] ? <span className="anchormender-pill anchormender-pill--ok">{ __( 'Inserted', 'anchormender' ) }</span> : <Button variant="secondary" disabled={ busy || ! s.can_edit || ! s.placement.sentence } onClick={ () => insert( s ) }>{ __( 'Insert', 'anchormender' ) }</Button> }
									</div>
								</li>
							) ) }
						</ul>

						<h3>{ sprintf( __( 'Outbound internal links (%d)', 'anchormender' ), d.outbound.length ) }</h3>
						<ul className="anchormender-list">{ d.outbound.map( ( l, i ) => <li key={ i }>{ l.post_title || '#' + l.target_id } <span className="anchormender-muted">“{ l.anchor }”</span>{ l.broken && <span className="anchormender-pill anchormender-pill--bad">{ l.post_status || __( 'missing', 'anchormender' ) }</span> }</li> ) }</ul>

						{ Object.keys( d.anchors ).length > 0 && (
							<>
								<h3>{ __( 'Anchor text distribution', 'anchormender' ) }</h3>
								<ul className="anchormender-list">{ Object.entries( d.anchors ).map( ( [ a, c ] ) => <li key={ a }><code>{ a || '(empty)' }</code> × { c }</li> ) }</ul>
							</>
						) }
					</>
				) }
			</div>
		</div>
	);
}
