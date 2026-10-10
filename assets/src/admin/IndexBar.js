import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import data, { api } from './api';

export default function IndexBar( { onDone } ) {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const timer = useRef();

	const load = async () => {
		try {
			const s = await api.get( '/index/status' );
			setStatus( s );
			return s;
		} catch ( e ) {
			setError( e.message || 'Error' );
			return null;
		}
	};
	useEffect( () => {
		load();
		return () => clearTimeout( timer.current );
	}, [] );
	useEffect( () => {
		if ( ! status || ! status.running ) {
			return;
		}
		timer.current = setTimeout( async () => {
			let s;
			try {
				s = await api.post( '/index/run-batch' );
				setStatus( s );
			} catch ( e ) {
				s = await load();
			}
			if ( s && ! s.running && onDone ) {
				onDone( s );
			}
		}, 1500 );
		return () => clearTimeout( timer.current );
	}, [ status ] );

	const rebuild = async () => {
		setError( '' );
		try {
			setStatus( await api.post( '/index/rebuild' ) );
		} catch ( e ) {
			setError( e.message || 'Error' );
		}
	};
	const cancel = async () => {
		setStatus( await api.del( '/index' ) );
	};

	if ( ! status ) {
		return <div className="anchormender-bar">{ __( 'Loading…', 'anchormender' ) }</div>;
	}
	const pct = status.total ? Math.round( ( status.done / status.total ) * 100 ) : 0;
	return (
		<div className="anchormender-bar">
			{ status.running ? (
				<>
					<div className="anchormender-bar__main">
						<div className="anchormender-progress"><span style={ { width: pct + '%' } } /></div>
						<div className="anchormender-muted">{ sprintf( __( 'Indexing %1$d of %2$d posts…', 'anchormender' ), status.done, status.total ) }</div>
					</div>
					<Button variant="secondary" isDestructive onClick={ cancel }>{ __( 'Cancel', 'anchormender' ) }</Button>
				</>
			) : (
				<>
					<div className="anchormender-bar__main">
						<strong>{ status.indexed > 0 ? sprintf( _n( '%d post indexed', '%d posts indexed', status.indexed, 'anchormender' ), status.indexed ) : __( 'The content index has not been built yet.', 'anchormender' ) }</strong>
						<div className="anchormender-muted">
							{ status.dirty > 0 ? sprintf( _n( '%d post changed since — it is re-indexed on save.', '%d posts changed since — they are re-indexed on save.', status.dirty, 'anchormender' ), status.dirty ) : ( status.finished ? __( 'Up to date.', 'anchormender' ) : '' ) }
						</div>
					</div>
					<Button variant={ status.indexed > 0 ? 'secondary' : 'primary' } onClick={ rebuild }>{ status.indexed > 0 ? __( 'Rebuild index', 'anchormender' ) : __( 'Build index', 'anchormender' ) }</Button>
				</>
			) }
			{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
		</div>
	);
}
