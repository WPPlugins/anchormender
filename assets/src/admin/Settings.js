import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice, SelectControl, Spinner, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api } from './api';

const TABS = [ [ 'indexing', __( 'Indexing', 'anchormender' ) ], [ 'suggestions', __( 'Suggestions', 'anchormender' ) ], [ 'ai', __( 'AI assist', 'anchormender' ) ], [ 'advanced', __( 'Advanced', 'anchormender' ) ] ];

export default function Settings() {
	const [ tab, setTab ] = useState( () => new URLSearchParams( window.location.search ).get( 'tab' ) || 'indexing' );
	const [ s, setS ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ aiKey, setAiKey ] = useState( '' );
	useEffect( () => {
		api.get( '/settings' ).then( setS );
	}, [] );
	const set = ( k, v ) => setS( ( x ) => ( { ...x, [ k ]: v } ) );
	const save = async ( extra ) => {
		setBusy( true );
		try {
			const body = { ...s, ...( extra || {} ) };
			if ( aiKey ) {
				body.ai_key = aiKey;
			}
			delete body.ai_key_hint;
			delete body.ai_usage;
			delete body.ai_core_supported;
			delete body.connectors_url;
			delete body.available_post_types;
			delete body.available_taxonomies;
			delete body.keywords;
			setS( await api.post( '/settings', body ) );
			setAiKey( '' );
			setNotice( { status: 'success', text: __( 'Settings saved.', 'anchormender' ) } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	if ( ! s ) {
		return <Spinner />;
	}
	return (
		<div className="anchormender-app anchormender-settings">
			<div className="anchormender-header"><h1>{ __( 'Anchormender settings', 'anchormender' ) }</h1></div>
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<nav className="anchormender-tabsbar">{ TABS.map( ( [ id, label ] ) => <button key={ id } type="button" className={ tab === id ? 'is-active' : '' } onClick={ () => setTab( id ) }>{ label }</button> ) }</nav>
			<div className="anchormender-card">
				{ tab === 'indexing' && (
					<>
						<h2>{ __( 'What to index and suggest', 'anchormender' ) }</h2>
						<div className="anchormender-checks">{ s.available_post_types.map( ( t ) => <CheckboxControl key={ t.slug } label={ t.label } checked={ s.post_types.includes( t.slug ) } onChange={ ( on ) => set( 'post_types', on ? [ ...s.post_types, t.slug ] : s.post_types.filter( ( x ) => x !== t.slug ) ) } __nextHasNoMarginBottom /> ) }</div>
						<TextControl label={ __( 'Exclude post IDs (comma separated)', 'anchormender' ) } value={ ( s.excluded_ids || [] ).join( ', ' ) } onChange={ ( v ) => set( 'excluded_ids', v.split( /[\s,]+/ ).filter( Boolean ) ) } __nextHasNoMarginBottom />
						<TextControl label={ __( 'Exclude posts in term IDs (comma separated)', 'anchormender' ) } value={ ( s.excluded_terms || [] ).join( ', ' ) } onChange={ ( v ) => set( 'excluded_terms', v.split( /[\s,]+/ ).filter( Boolean ) ) } __nextHasNoMarginBottom />
						<TextControl type="number" label={ __( 'Index batch size', 'anchormender' ) } value={ s.index_batch } onChange={ ( v ) => set( 'index_batch', v ) } __nextHasNoMarginBottom />
						<p className="description">{ __( 'Rebuild the index from Anchormender → Report after changing post types.', 'anchormender' ) }</p>
					</>
				) }
				{ tab === 'suggestions' && (
					<>
						<h2>{ __( 'Suggestions', 'anchormender' ) }</h2>
						<div className="anchormender-grid2">
							<TextControl type="number" label={ __( 'Minimum relevance score (1–90)', 'anchormender' ) } value={ s.min_score } onChange={ ( v ) => set( 'min_score', v ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Suggestions per post', 'anchormender' ) } value={ s.max_suggestions } onChange={ ( v ) => set( 'max_suggestions', v ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Max links per paragraph', 'anchormender' ) } value={ s.max_per_paragraph } onChange={ ( v ) => set( 'max_per_paragraph', v ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Max links added per post (bulk)', 'anchormender' ) } value={ s.max_links_per_post } onChange={ ( v ) => set( 'max_links_per_post', v ) } __nextHasNoMarginBottom />
						</div>
						<ToggleControl label={ __( 'Refresh block editor sidebar suggestions automatically while writing', 'anchormender' ) } checked={ !! s.auto_refresh } onChange={ ( v ) => set( 'auto_refresh', v ) } __nextHasNoMarginBottom />
						<TextareaControl label={ __( 'Extra stop-words (comma or newline separated)', 'anchormender' ) } value={ s.extra_stopwords } onChange={ ( v ) => set( 'extra_stopwords', v ) } rows={ 3 } __nextHasNoMarginBottom />
						<h3>{ __( 'Target keywords', 'anchormender' ) }</h3>
						<p className="description">{ __( 'Editors can give each post up to 10 target keywords in the editor. When another post contains one of those exact phrases, that link is suggested first, with the phrase as the anchor.', 'anchormender' ) }</p>
						{ s.keywords && s.keywords.over_limit && (
							<Notice status="warning" isDismissible={ false }>
								{ sprintf(
									/* translators: 1: number of target keyword phrases, 2: number scanned. */
									__( 'Your site has %1$d target keyword phrases in one language. Only the phrases of the most recently modified posts, %2$d phrases, are looked for in post text.', 'anchormender' ),
									s.keywords.max_phrases,
									s.keywords.scan_limit
								) }
							</Notice>
						) }
					</>
				) }
				{ tab === 'ai' && (
					<>
						<h2>{ __( 'AI rerank', 'anchormender' ) }</h2>
						<p className="description">{ __( 'Off by default. None of your content is sent until you click “AI rerank” in the block editor sidebar and then Run after seeing the token estimate. Each run sends the title, the headings and up to the first 1,500 characters of text of the post you are editing (unsaved changes included), plus the titles and excerpts (up to 160 characters each) of up to 20 candidate posts, to the provider you choose.', 'anchormender' ) }</p>
						<ToggleControl label={ __( 'Enable AI assist', 'anchormender' ) } checked={ !! s.ai_enabled } onChange={ ( v ) => set( 'ai_enabled', v ) } __nextHasNoMarginBottom />
						<SelectControl label={ __( 'Provider', 'anchormender' ) } value={ s.ai_provider } onChange={ ( v ) => set( 'ai_provider', v ) } options={ [ ...( s.ai_core_supported || s.ai_provider === 'wordpress' ? [ { label: __( 'WordPress AI (Settings → Connectors)', 'anchormender' ), value: 'wordpress' } ] : [] ), { label: __( 'OpenAI (your own key)', 'anchormender' ), value: 'openai' }, { label: __( 'Anthropic (your own key)', 'anchormender' ), value: 'anthropic' }, { label: __( 'Google Gemini (your own key)', 'anchormender' ), value: 'gemini' }, { label: __( 'OpenAI-compatible endpoint (your own key)', 'anchormender' ), value: 'compatible' } ] } __nextHasNoMarginBottom />
						{ s.ai_provider === 'wordpress' && ( s.ai_core_supported ? (
							<p className="description">{ __( 'Uses the AI provider connected under Settings → Connectors. WordPress picks the provider and model and keeps the API key; Anchormender stores no key for it.', 'anchormender' ) } <a href={ s.connectors_url }>{ __( 'Open Connectors', 'anchormender' ) }</a></p>
						) : (
							<Notice status="warning" isDismissible={ false }>{ __( 'This option needs WordPress 7.0 or later with AI features available. Choose a provider with your own key instead.', 'anchormender' ) }</Notice>
						) ) }
						{ s.ai_provider === 'compatible' && <TextControl label={ __( 'Base URL', 'anchormender' ) } value={ s.ai_base_url } onChange={ ( v ) => set( 'ai_base_url', v ) } __nextHasNoMarginBottom /> }
						{ s.ai_provider !== 'wordpress' && (
							<>
								<TextControl label={ __( 'Model (blank = provider default)', 'anchormender' ) } value={ s.ai_model } onChange={ ( v ) => set( 'ai_model', v ) } __nextHasNoMarginBottom />
								<TextControl type="password" label={ s.ai_key_hint ? sprintf( __( 'API key (saved, ends in %s) — enter a new one to replace', 'anchormender' ), s.ai_key_hint ) : __( 'API key', 'anchormender' ) } value={ aiKey } onChange={ setAiKey } autoComplete="off" __nextHasNoMarginBottom />
							</>
						) }
						{ s.ai_key_hint && <Button variant="link" isDestructive onClick={ () => save( { ai_key_clear: true } ) }>{ __( 'Remove saved key', 'anchormender' ) }</Button> }
						{ s.ai_usage && s.ai_usage.calls > 0 && <p className="anchormender-muted">{ sprintf( __( 'Last 30 days: %1$d calls, %2$d tokens.', 'anchormender' ), s.ai_usage.calls, s.ai_usage.tokens_in + s.ai_usage.tokens_out ) }</p> }
					</>
				) }
				{ tab === 'advanced' && (
					<>
						<h2>{ __( 'Advanced', 'anchormender' ) }</h2>
						<ToggleControl label={ __( 'Keep data when the plugin is uninstalled', 'anchormender' ) } checked={ !! s.keep_data } onChange={ ( v ) => set( 'keep_data', v ) } __nextHasNoMarginBottom />
					</>
				) }
				<p className="anchormender-save"><Button variant="primary" disabled={ busy } onClick={ () => save() }>{ __( 'Save settings', 'anchormender' ) }</Button></p>
			</div>
		</div>
	);
}
