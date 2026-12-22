import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useRef, useState, useCallback } from '@wordpress/element';
import { Button, Spinner, Notice, TextControl, PanelBody, FormTokenField } from '@wordpress/components';
import { applyFormat, create, toHTMLString } from '@wordpress/rich-text';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

const data = window.anchormenderData || {};
apiFetch.use( apiFetch.createRootURLMiddleware( data.restUrl ? data.restUrl.replace( /anchormender\/v1\/?$/, '' ) : '/wp-json/' ) );
apiFetch.use( apiFetch.createNonceMiddleware( data.nonce || '' ) );
const post = ( path, body ) => apiFetch( { path: '/anchormender/v1' + path, method: 'POST', data: body || {} } );
const get = ( path ) => apiFetch( { path: '/anchormender/v1' + path } );
const MAX_KEYWORDS = 10;
const keywordLabel = <span className="anchormender-pill anchormender-pill--keyword">{ __( 'Target keyword', 'anchormender' ) }</span>;

const richToHtml = ( content ) => {
	if ( typeof content === 'string' ) {
		return content;
	}
	if ( content && typeof content.toHTMLString === 'function' ) {
		return content.toHTMLString();
	}
	if ( content && content.formats ) {
		return toHTMLString( { value: content } );
	}
	return String( content || '' );
};
const stripTags = ( html ) => ( html || '' ).replace( /<[^>]+>/g, '' ).replace( /&nbsp;/g, ' ' ).replace( /\s+/g, ' ' ).trim();
const wordCount = ( html ) => stripTags( html ).split( /\s+/ ).filter( Boolean ).length;

function findBlockWithSentence( blocks, sentence, anchor ) {
	const key = stripTags( sentence ).slice( 0, 60 ).toLowerCase();
	const walk = ( list ) => {
		for ( const b of list ) {
			if ( [ 'core/paragraph', 'core/quote', 'core/list-item' ].includes( b.name ) && typeof b.attributes.content !== 'undefined' ) {
				const raw = richToHtml( b.attributes.content );
				const text = stripTags( raw ).toLowerCase();
				if ( text.includes( key ) && text.includes( anchor.toLowerCase() ) ) {
					return b;
				}
			}
			if ( b.innerBlocks && b.innerBlocks.length ) {
				const f = walk( b.innerBlocks );
				if ( f ) {
					return f;
				}
			}
		}
		return null;
	};
	return walk( blocks );
}

function insertLinkInBlock( block, anchor, url, updateBlockAttributes ) {
	const value = create( { html: richToHtml( block.attributes.content ) } );
	const lower = value.text.toLowerCase();
	const start = lower.indexOf( anchor.toLowerCase() );
	if ( start < 0 ) {
		return false;
	}
	const end = start + anchor.length;
	// Refuse if the text is already inside a link, inline code or a keyboard key.
	for ( let i = start; i < end; i++ ) {
		if ( ( value.formats[ i ] || [] ).some( ( f ) => [ 'core/link', 'core/code', 'core/keyboard' ].includes( f.type ) ) ) {
			return false;
		}
	}
	const next = applyFormat( value, { type: 'core/link', attributes: { url } }, start, end );
	const html = toHTMLString( { value: next } );
	updateBlockAttributes( block.clientId, { content: html } );
	return true;
}

function Suggestion( { s, onInsert, onSkip, busy, inserted, canInsert } ) {
	const [ anchor, setAnchor ] = useState( s.placement.anchor );
	const [ editing, setEditing ] = useState( false );
	useEffect( () => setAnchor( s.placement.anchor ), [ s.placement.anchor ] );
	return (
		<div className={ 'anchormender-sg' + ( inserted ? ' is-done' : '' ) }>
			<div className="anchormender-sg__head"><a href={ s.permalink } target="_blank" rel="noreferrer">{ s.title }</a><span className="anchormender-score">{ s.score }%</span></div>
			{ s.keyword && <div>{ keywordLabel }</div> }
			{ s.placement.sentence ? (
				<p className="anchormender-sg__sentence">
					{ s.placement.sentence.split( new RegExp( '(' + anchor.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + ')', 'i' ) ).map( ( part, i ) => ( part.toLowerCase() === anchor.toLowerCase() ? <mark key={ i }>{ part }</mark> : <span key={ i }>{ part }</span> ) ) }
				</p>
			) : <p className="anchormender-muted">{ __( 'No sentence matched yet — place the link where it fits.', 'anchormender' ) }</p> }
			{ s.ai_why && <p className="anchormender-muted">✦ { s.ai_why }</p> }
			<div className="anchormender-sg__anchor">
				{ editing ? <TextControl value={ anchor } onChange={ setAnchor } onBlur={ () => setEditing( false ) } __nextHasNoMarginBottom /> : <span>{ __( 'anchor:', 'anchormender' ) } <code>{ anchor }</code> <Button size="small" variant="link" onClick={ () => setEditing( true ) }>{ __( 'change', 'anchormender' ) }</Button></span> }
			</div>
			<div className="anchormender-sg__actions">
				{ inserted && <span className="anchormender-pill anchormender-pill--ok">{ __( 'Inserted', 'anchormender' ) }</span> }
				{ ! inserted && canInsert && <Button variant="primary" size="small" disabled={ busy || ! s.placement.sentence } onClick={ () => onInsert( s, anchor ) }>{ __( 'Insert', 'anchormender' ) }</Button> }
				<Button variant="tertiary" size="small" disabled={ busy } onClick={ () => onSkip( s ) }>{ __( 'Skip', 'anchormender' ) }</Button>
			</div>
		</div>
	);
}

function KeywordsPanel( { postId } ) {
	const [ saved, setSaved ] = useState( null );
	const [ tokens, setTokens ] = useState( [] );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	useEffect( () => {
		if ( ! postId ) {
			return;
		}
		get( '/keywords/' + postId ).then( ( r ) => {
			setSaved( r.keywords );
			setTokens( r.keywords );
		} ).catch( ( e ) => setError( e.message ) );
	}, [ postId ] );
	const onChange = ( next ) => {
		const seen = {};
		setTokens( next.map( ( t ) => String( typeof t === 'string' ? t : t.value ).replace( /\s+/g, ' ' ).trim() ).filter( ( t ) => {
			const key = t.toLowerCase();
			if ( ! t || seen[ key ] ) {
				return false;
			}
			seen[ key ] = true;
			return true;
		} ) );
		setError( '' );
		setNotice( '' );
	};
	const save = async () => {
		setSaving( true );
		setError( '' );
		try {
			const r = await post( '/keywords/' + postId, { keywords: tokens } );
			setSaved( r.keywords );
			setTokens( r.keywords );
			setNotice( __( 'Keywords saved.', 'anchormender' ) );
		} catch ( e ) {
			setError( e.message );
		}
		setSaving( false );
	};
	const over = tokens.length > MAX_KEYWORDS;
	const dirty = saved !== null && JSON.stringify( saved ) !== JSON.stringify( tokens );
	return (
		<PanelBody title={ __( 'Target keywords', 'anchormender' ) } initialOpen={ true }>
			{ saved === null && ! error && <Spinner /> }
			{ saved !== null && (
				<>
					<FormTokenField
						label={ __( 'Phrases other posts should link here with', 'anchormender' ) }
						value={ tokens }
						onChange={ onChange }
						tokenizeOnBlur
						__experimentalExpandOnFocus={ false }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<p className={ 'anchormender-keywords__count' + ( over ? ' is-over' : '' ) } aria-live="polite">
						{ sprintf( /* translators: 1: number of keywords, 2: maximum. */ __( '%1$d of %2$d', 'anchormender' ), tokens.length, MAX_KEYWORDS ) }
					</p>
					<p className="anchormender-muted">{ __( 'When another post contains one of these exact phrases, Anchormender suggests linking it here with that phrase. “hosting cost” does not match “hosting costs”; add both if you want both.', 'anchormender' ) }</p>
					{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
					{ notice && ! dirty && <p className="anchormender-muted" role="status">{ notice }</p> }
					<Button variant="secondary" size="small" disabled={ saving || ! dirty || over } isBusy={ saving } onClick={ save }>{ __( 'Save keywords', 'anchormender' ) }</Button>
				</>
			) }
			{ saved === null && error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		</PanelBody>
	);
}

function Sidebar() {
	const { postId, title, content, blocks, postType } = useSelect( ( select ) => {
		const e = select( 'core/editor' );
		return {
			postId: e.getCurrentPostId(),
			title: e.getEditedPostAttribute( 'title' ),
			content: e.getEditedPostContent(),
			blocks: select( 'core/block-editor' ).getBlocks(),
			postType: e.getCurrentPostType(),
		};
	}, [] );
	const { updateBlockAttributes } = useDispatch( 'core/block-editor' );
	const { createNotice } = useDispatch( 'core/notices' );
	const [ items, setItems ] = useState( null );
	const [ skipped, setSkipped ] = useState( [] );
	const [ linkFrom, setLinkFrom ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ inserted, setInserted ] = useState( {} );
	const [ estimate, setEstimate ] = useState( null );
	const [ indexed, setIndexed ] = useState( null );
	const [ builder, setBuilder ] = useState( false );
	const lastWords = useRef( 0 );
	const timer = useRef();

	const refresh = useCallback( async () => {
		setBusy( true );
		setError( '' );
		try {
			const r = await post( '/suggest', { post_id: postId, title, content } );
			setItems( r.items );
			setSkipped( r.skipped );
			setIndexed( r.indexed );
			setBuilder( !! r.builder );
			lastWords.current = wordCount( content );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	}, [ postId, title, content ] );

	useEffect( () => {
		refresh();
	}, [] );
	useEffect( () => {
		if ( ! data.autoRefresh || items === null ) {
			return;
		}
		const words = wordCount( content );
		if ( Math.abs( words - lastWords.current ) < 50 ) {
			return;
		}
		clearTimeout( timer.current );
		timer.current = setTimeout( refresh, 2000 );
		return () => clearTimeout( timer.current );
	}, [ content ] );

	const insert = ( s, anchor ) => {
		const block = findBlockWithSentence( blocks, s.placement.sentence, anchor );
		if ( ! block || ! insertLinkInBlock( block, anchor, s.permalink, updateBlockAttributes ) ) {
			setError( __( 'Could not find that sentence in the editor — the text may have changed. Refresh suggestions.', 'anchormender' ) );
			return;
		}
		setInserted( ( x ) => ( { ...x, [ s.target_id ]: true } ) );
		createNotice( 'success', sprintf( __( 'Linked “%1$s” to %2$s. Save to keep it.', 'anchormender' ), anchor, s.title ), { type: 'snackbar' } );
	};
	const skip = async ( s ) => {
		setItems( ( list ) => list.filter( ( x ) => x.target_id !== s.target_id ) );
		const r = await post( '/skip', { post_id: postId, target_id: s.target_id } );
		setSkipped( r.skipped.map( ( id ) => ( { target_id: id, title: id === s.target_id ? s.title : ( skipped.find( ( k ) => k.target_id === id ) || {} ).title } ) ) );
	};
	const unskip = async ( id ) => {
		await post( '/skip', { post_id: postId, target_id: id, undo: true } );
		refresh();
	};
	const loadLinkFrom = async () => {
		setLinkFrom( [] );
		const r = await post( '/link-from', { post_id: postId } );
		setLinkFrom( r.items );
	};
	const insertFrom = async ( lf ) => {
		setBusy( true );
		try {
			await post( '/insert', { source_id: lf.source_id, target_id: postId, anchor: lf.placement.anchor, paragraph_hash: lf.placement.paragraph_hash } );
			setLinkFrom( ( list ) => list.map( ( x ) => ( x.source_id === lf.source_id ? { ...x, done: true } : x ) ) );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const rerankEstimate = async () => {
		setBusy( true );
		try {
			setEstimate( await post( '/suggest/rerank', { post_id: postId, title, content, estimate: true } ) );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	const rerank = async () => {
		setBusy( true );
		try {
			const r = await post( '/suggest/rerank', { post_id: postId, title, content } );
			setItems( r.items );
			setEstimate( null );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};

	return (
		<>
			<PluginSidebarMoreMenuItem target="anchormender-sidebar">{ __( 'Anchormender', 'anchormender' ) }</PluginSidebarMoreMenuItem>
			<PluginSidebar name="anchormender-sidebar" title={ __( 'Anchormender', 'anchormender' ) } icon="admin-links">
				<div className="anchormender-sidebar">
					<div className="anchormender-sidebar__head">
						<strong>{ items ? sprintf( __( 'Suggested links (%d)', 'anchormender' ), items.length ) : __( 'Suggested links', 'anchormender' ) }</strong>
						<Button size="small" variant="secondary" disabled={ busy } onClick={ refresh }>↻ { __( 'Refresh', 'anchormender' ) }</Button>
					</div>
					{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
					{ items === null && <Spinner /> }
					{ builder && <Notice status="info" isDismissible={ false }>{ __( 'This post is built with a page builder, so Anchormender will not insert links into it.', 'anchormender' ) }</Notice> }
					{ indexed === 0 && <Notice status="warning" isDismissible={ false }>{ __( 'The content index is empty.', 'anchormender' ) } <a href={ data.reportUrl }>{ __( 'Build it in Anchormender → Report.', 'anchormender' ) }</a></Notice> }
					{ items && items.length === 0 && indexed > 0 && <p className="anchormender-muted">{ __( 'No related posts found yet. Write a bit more and refresh.', 'anchormender' ) }</p> }
					{ items && items.map( ( s ) => <Suggestion key={ s.target_id } s={ s } onInsert={ insert } onSkip={ skip } busy={ busy } inserted={ inserted[ s.target_id ] } canInsert={ ! builder } /> ) }
					{ data.aiEnabled && items && items.length > 0 && (
						<div className="anchormender-sidebar__ai">
							{ ! estimate && <Button variant="secondary" size="small" disabled={ busy } onClick={ rerankEstimate }>✦ { __( 'AI rerank…', 'anchormender' ) }</Button> }
							{ estimate && (
								<Notice status="info" isDismissible={ false }>
									<p>{ estimate.provider === 'wordpress'
										? sprintf( __( 'Sends ~%d tokens to the AI provider connected under Settings → Connectors.', 'anchormender' ), estimate.tokens )
										: sprintf( __( 'Sends ~%1$d tokens to %2$s (≈ $%3$s).', 'anchormender' ), estimate.tokens, estimate.provider, Number( estimate.cost ).toFixed( 4 ) ) }</p>
									<Button variant="primary" size="small" disabled={ busy } onClick={ rerank }>{ __( 'Run', 'anchormender' ) }</Button> <Button variant="link" size="small" onClick={ () => setEstimate( null ) }>{ __( 'Cancel', 'anchormender' ) }</Button>
								</Notice>
							) }
						</div>
					) }
					{ skipped.length > 0 && (
						<PanelBody title={ sprintf( __( 'Skipped (%d)', 'anchormender' ), skipped.length ) } initialOpen={ false }>
							{ skipped.map( ( k ) => <div key={ k.target_id } className="anchormender-skipped">{ k.title || '#' + k.target_id } <Button variant="link" size="small" onClick={ () => unskip( k.target_id ) }>{ __( 'Restore', 'anchormender' ) }</Button></div> ) }
						</PanelBody>
					) }
					<KeywordsPanel postId={ postId } />
					<PanelBody title={ __( 'Link from other posts on the same topic', 'anchormender' ) } initialOpen={ false } onToggle={ ( open ) => open && linkFrom === null && loadLinkFrom() }>
						{ linkFrom === null && <Button variant="secondary" size="small" onClick={ loadLinkFrom }>{ __( 'Find posts that could link here', 'anchormender' ) }</Button> }
						{ linkFrom && linkFrom.length === 0 && <p className="anchormender-muted">{ __( 'Nothing found yet. Publish first so the post is indexed.', 'anchormender' ) }</p> }
						{ linkFrom && linkFrom.map( ( lf ) => (
							<div key={ lf.source_id } className="anchormender-sg">
								<div className="anchormender-sg__head"><a href={ lf.edit_link }>{ lf.title }</a><span className="anchormender-score">{ lf.score }%</span></div>
								{ lf.keyword && <div>{ keywordLabel }</div> }
								{ lf.placement.sentence && <p className="anchormender-sg__sentence">{ lf.placement.sentence }</p> }
								<div className="anchormender-sg__actions">{ lf.done ? <span className="anchormender-pill anchormender-pill--ok">{ __( 'Added', 'anchormender' ) }</span> : <Button variant="secondary" size="small" disabled={ busy || ! lf.placement.sentence } onClick={ () => insertFrom( lf ) }>{ __( 'Add link in that post', 'anchormender' ) }</Button> }</div>
							</div>
						) ) }
					</PanelBody>
				</div>
			</PluginSidebar>
		</>
	);
}

registerPlugin( 'anchormender', { render: Sidebar } );
