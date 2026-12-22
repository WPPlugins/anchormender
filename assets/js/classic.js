/* global anchormenderData, jQuery, tinymce */
( function ( $ ) {
	'use strict';
	var box = document.getElementById( 'anchormender-classic' );
	if ( ! box ) {
		return;
	}
	var postId = parseInt( box.getAttribute( 'data-post' ), 10 );
	var list = document.getElementById( 'anchormender-classic-list' );
	var i18n = anchormenderData.i18n;
	var builder = false;

	// POST to the plugin's REST API; rejects with the server's error message on a non-2xx reply.
	function call( path, body ) {
		return fetch( anchormenderData.restUrl + path, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': anchormenderData.nonce }, body: JSON.stringify( body ), credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json().catch( function () {
					return {};
				} ).then( function ( json ) {
					if ( ! r.ok ) {
						throw new Error( json && json.message ? json.message : i18n.error );
					}
					return json;
				} );
			} );
	}
	// The main editor (#content) in the Visual tab, or null when the Text tab is showing.
	function visualEditor() {
		var ed = window.tinymce ? tinymce.get( 'content' ) : null;
		return ed && ! ed.isHidden() ? ed : null;
	}
	// Current editor content, unsaved changes included.
	function currentContent() {
		var ed = visualEditor();
		if ( ed ) {
			return ed.getContent();
		}
		var ta = document.getElementById( 'content' );
		return ta ? ta.value : '';
	}
	function setContent( html ) {
		var ed = visualEditor();
		if ( ed ) {
			ed.undoManager.transact( function () {
				ed.setContent( html );
			} );
			ed.setDirty( true );
			return;
		}
		var ta = document.getElementById( 'content' );
		if ( ta ) {
			ta.value = html;
			$( ta ).trigger( 'input' ).trigger( 'change' );
		}
	}
	function message( li, text, isError ) {
		var old = li.querySelector( '.anchormender-classic-msg' );
		if ( old ) {
			old.remove();
		}
		if ( ! text ) {
			return;
		}
		var n = document.createElement( 'div' );
		n.className = 'anchormender-classic-msg ' + ( isError ? 'anchormender-error' : 'anchormender-muted' );
		n.setAttribute( 'role', isError ? 'alert' : 'status' );
		n.textContent = text;
		li.appendChild( n );
	}
	function note( text ) {
		var li = document.createElement( 'li' );
		li.className = 'anchormender-muted';
		li.textContent = text;
		list.appendChild( li );
	}
	// Ask the server to link the anchor in the current content (same rules as bulk and "Add link in that
	// post"); the editor is only changed when the anchor could be placed.
	function insert( s, li, button ) {
		var anchor = li.querySelector( 'input' ).value.trim();
		if ( ! anchor ) {
			return;
		}
		var sent = currentContent();
		button.disabled = true;
		message( li, '' );
		call( '/link-content', { post_id: postId, target_id: s.target_id, anchor: anchor, content: sent, paragraph_hash: s.placement.paragraph_hash || '' } )
			.then( function ( r ) {
				if ( currentContent() !== sent ) {
					throw new Error( i18n.changed );
				}
				setContent( r.content );
				button.textContent = '✓';
				message( li, i18n.inserted, false );
			} )
			.catch( function ( e ) {
				button.disabled = false;
				message( li, e.message || i18n.error, true );
			} );
	}
	// indexed: number of posts in the index, as returned by /suggest.
	function render( items, indexed ) {
		list.innerHTML = '';
		if ( builder ) {
			note( i18n.builder );
		}
		if ( 0 === indexed ) {
			note( i18n.empty );
			return;
		}
		if ( ! items.length ) {
			note( i18n.none );
			return;
		}
		items.forEach( function ( s ) {
			var li = document.createElement( 'li' );
			li.className = 'anchormender-classic-item';
			li.innerHTML = '<strong></strong> <span class="anchormender-score"></span><br><input type="text" class="widefat anchormender-classic-anchor"><br><button type="button" class="button button-small anchormender-ins"></button> <button type="button" class="button-link anchormender-skip"></button>';
			li.querySelector( 'strong' ).textContent = s.title;
			if ( s.keyword ) {
				var pill = document.createElement( 'span' );
				pill.className = 'anchormender-pill anchormender-pill--keyword';
				pill.textContent = i18n.keyword;
				li.querySelector( 'strong' ).after( pill );
			}
			li.querySelector( '.anchormender-score' ).textContent = s.score + '%';
			li.querySelector( 'input' ).value = s.placement.anchor;
			li.querySelector( 'input' ).setAttribute( 'aria-label', i18n.anchor );
			var ins = li.querySelector( '.anchormender-ins' );
			if ( builder ) {
				ins.remove();
			} else {
				ins.textContent = i18n.insert;
				ins.addEventListener( 'click', function () {
					insert( s, li, ins );
				} );
			}
			li.querySelector( '.anchormender-skip' ).textContent = i18n.skip;
			li.querySelector( '.anchormender-skip' ).addEventListener( 'click', function () {
				call( '/skip', { post_id: postId, target_id: s.target_id } ).catch( function () {} );
				li.remove();
			} );
			list.appendChild( li );
		} );
	}
	function refresh() {
		list.innerHTML = '';
		note( '…' );
		call( '/suggest', { post_id: postId, content: currentContent(), title: $( '#title' ).val() } )
			.then( function ( r ) {
				builder = !! r.builder;
				render( r.items || [], parseInt( r.indexed, 10 ) || 0 );
			} )
			.catch( function ( e ) {
				list.innerHTML = '';
				note( e.message || i18n.error );
			} );
	}
	document.getElementById( 'anchormender-classic-refresh' ).addEventListener( 'click', refresh );
	refresh();

	// Target keywords: one phrase per line, saved through POST /keywords/{id}.
	var kwField = document.getElementById( 'anchormender-classic-keywords' );
	var kwCount = document.getElementById( 'anchormender-classic-keywords-count' );
	var kwMsg = document.getElementById( 'anchormender-classic-keywords-msg' );
	var kwSave = document.getElementById( 'anchormender-classic-keywords-save' );
	var kwMax = 10;
	function phrases() {
		var seen = {};
		return kwField.value.split( /\n/ ).map( function ( p ) {
			return p.replace( /\s+/g, ' ' ).trim();
		} ).filter( function ( p ) {
			var key = p.toLowerCase();
			if ( ! p || seen[ key ] ) {
				return false;
			}
			seen[ key ] = true;
			return true;
		} );
	}
	function updateCount() {
		var n = phrases().length;
		kwCount.textContent = i18n.count.replace( '%1$d', n ).replace( '%2$d', kwMax );
		kwCount.className = n > kwMax ? 'anchormender-error' : 'anchormender-muted';
	}
	function kwMessage( text, isError ) {
		kwMsg.textContent = text;
		kwMsg.className = isError ? 'anchormender-error' : 'anchormender-muted';
		kwMsg.setAttribute( 'role', isError ? 'alert' : 'status' );
	}
	if ( kwField && kwSave ) {
		kwField.addEventListener( 'input', function () {
			updateCount();
			kwMessage( '', false );
		} );
		kwSave.addEventListener( 'click', function () {
			var list = phrases();
			if ( list.length > kwMax ) {
				kwMessage( i18n.tooMany, true );
				return;
			}
			kwSave.disabled = true;
			call( '/keywords/' + postId, { keywords: list } )
				.then( function ( r ) {
					kwField.value = ( r.keywords || [] ).join( '\n' );
					updateCount();
					kwMessage( i18n.saved, false );
				} )
				.catch( function ( e ) {
					kwMessage( e.message || i18n.error, true );
				} )
				.then( function () {
					kwSave.disabled = false;
				} );
		} );
	}
} )( jQuery );
