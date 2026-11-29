import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { formatPickupSearchCity, groupPickupSearchResults } from '../utils/shipbg-pickup-search';

let returnToSearch = false;
let selectionAnnouncement = '';
let searchOpenIntent = false;
let nextSearchId = 0;

export default function PickupSearch( {
	query, points, loading, error, city, busy, onQueryChange, onRetry, onSelect,
	t, carrierIcon, carrierLabel, pointDetailsText,
} ) {
	const [ open, setOpen ] = useState( searchOpenIntent );
	const [ instanceId ] = useState( () => `shipbg-pickup-search-${ ++nextSearchId }` );
	const [ active, setActive ] = useState( -1 );
	const [ mobile, setMobile ] = useState( () => window.matchMedia( '(max-width: 768px)' ).matches );
	const [ above, setAbove ] = useState( false );
	const [ popupHeight, setPopupHeight ] = useState( 360 );
	const [ viewport, setViewport ] = useState( { height: window.innerHeight, top: 0 } );
	const [ announcement, setAnnouncement ] = useState( selectionAnnouncement );
	const root = useRef( null );
	const input = useRef( null );
	const trigger = useRef( null );
	const dialog = useRef( null );
	const skipFocusOpen = useRef( false );
	const { grouped, local, elsewhere, flat } = useMemo( () => groupPickupSearchResults( points, city ), [ points, city ] );
	const ordered = useMemo( () => [ ...local, ...elsewhere, ...flat ], [ local, elsewhere, flat ] );
	const ready = query.trim().length >= 2 && ! loading && ! error;
	const listId = `${ instanceId }-options`;
	const optionId = index => `${ listId }-${ index }`;
	const countMessage = t( 'search_count' ).replace( '%d', String( ordered.length ) );
	const statusMessage = query.trim().length < 2 ? t( 'search_hint' )
		: loading ? t( 'searching' )
			: error ? t( 'error' )
				: ordered.length === 0 ? t( 'search_empty' )
					: grouped && local.length === 0 && elsewhere.length > 0
						? `${ formatPickupSearchCity( t( 'search_no_local' ), city ) } ${ countMessage }`
						: countMessage;
	const openSearch = () => {
		searchOpenIntent = true;
		setOpen( true );
	};

	useEffect( () => {
		if ( open && ! mobile ) {
			input.current?.focus( { preventScroll: true } );
		}
	}, [ open, mobile ] );

	useEffect( () => {
		if ( returnToSearch && ! busy ) {
			returnToSearch = false;
			setAnnouncement( selectionAnnouncement );
			selectionAnnouncement = '';
			if ( document.activeElement === document.body || root.current?.contains( document.activeElement ) ) {
				const target = mobile ? trigger.current : input.current;
				skipFocusOpen.current = ! mobile && document.activeElement !== target;
				target?.focus( { preventScroll: true } );
			}
		}
	}, [ busy ] );

	useEffect( () => {
		const media = window.matchMedia( '(max-width: 768px)' );
		const resize = () => {
			setMobile( media.matches );
			setViewport( {
				height: window.visualViewport ? window.visualViewport.height : window.innerHeight,
				top: window.visualViewport ? window.visualViewport.offsetTop : 0,
			} );
			const rect = root.current?.getBoundingClientRect();
			if ( rect ) {
				const placeAbove = window.innerHeight - rect.bottom < 280 && rect.top > window.innerHeight - rect.bottom;
				setAbove( placeAbove );
				setPopupHeight( Math.min( 360, Math.max( 96, ( placeAbove ? rect.top : window.innerHeight - rect.bottom ) - 16 ) ) );
			}
		};
		resize();
		media.addEventListener( 'change', resize );
		window.addEventListener( 'resize', resize );
		window.addEventListener( 'scroll', resize, true );
		window.visualViewport?.addEventListener( 'resize', resize );
		window.visualViewport?.addEventListener( 'scroll', resize );
		return () => {
			media.removeEventListener( 'change', resize );
			window.removeEventListener( 'resize', resize );
			window.removeEventListener( 'scroll', resize, true );
			window.visualViewport?.removeEventListener( 'resize', resize );
			window.visualViewport?.removeEventListener( 'scroll', resize );
		};
	}, [ open ] );

	useEffect( () => {
		if ( ! open || ! mobile ) {
			return undefined;
		}
		const modal = dialog.current;
		const previousOverflow = document.body.style.overflow;
		modal.showModal();
		document.body.style.overflow = 'hidden';
		input.current?.focus( { preventScroll: true } );
		return () => {
			modal.close();
			document.body.style.overflow = previousOverflow;
		};
	}, [ open, mobile ] );

	useEffect( () => {
		setActive( -1 );
	}, [ query, points, city ] );

	useEffect( () => {
		if ( open ) {
			setAnnouncement( statusMessage );
		}
	}, [ open, statusMessage ] );

	useEffect( () => {
		if ( active >= 0 ) {
			document.getElementById( optionId( active ) )?.scrollIntoView( { block: 'nearest' } );
		}
	}, [ active ] );

	useEffect( () => {
		const outside = event => {
			if ( ! mobile && ! root.current?.contains( event.target ) && ! event.target.closest?.( '.shipbg-search' ) ) {
				searchOpenIntent = false;
				setOpen( false );
				setActive( -1 );
			}
		};
		document.addEventListener( 'pointerdown', outside );
		return () => document.removeEventListener( 'pointerdown', outside );
	}, [ mobile ] );

	const close = () => {
		searchOpenIntent = false;
		dialog.current?.close();
		setOpen( false );
		setActive( -1 );
		( mobile ? trigger.current : input.current )?.focus( { preventScroll: true } );
	};

	const choose = ( event, point ) => {
		close();
		returnToSearch = true;
		selectionAnnouncement = t( 'search_selected' ).replace( '%s', point.name );
		setAnnouncement( selectionAnnouncement );
		onSelect( event, point );
	};

	const onKeyDown = event => {
		if ( event.isComposing || event.nativeEvent?.isComposing ) {
			return;
		}
		if ( event.key === 'Escape' ) {
			event.preventDefault();
			event.stopPropagation();
			close();
		}
		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			openSearch();
			if ( ready && ordered.length ) {
				setActive( index => event.key === 'ArrowDown'
					? Math.min( index + 1, ordered.length - 1 )
					: index < 0 ? ordered.length - 1 : Math.max( index - 1, 0 ) );
			}
		}
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			if ( open && ready && active >= 0 && ordered[ active ] ) {
				choose( event, ordered[ active ] );
			} else if ( open && error ) {
				onRetry();
			} else {
				openSearch();
			}
		}
	};

	const highlight = text => {
		const needle = query.trim();
		const index = text.toLocaleLowerCase().indexOf( needle.toLocaleLowerCase() );
		if ( needle.length < 2 || index < 0 ) {
			return text;
		}
		return <>{ text.slice( 0, index ) }<strong className="shipbg-search-match">{ text.slice( index, index + needle.length ) }</strong>{ text.slice( index + needle.length ) }</>;
	};

	const renderOptions = ( items, offset ) => items.map( ( point, index ) => {
		const position = offset + index;
		const typeLabel = point.type === 'office' ? t( 'office' ) : point.type === 'locker' ? t( 'locker' ) : null;
		return <div
			id={ optionId( position ) }
			key={ point.id }
			role="option"
			aria-selected={ active === position }
			className={ `shipbg-search-option${ active === position ? ' is-active' : '' }` }
			data-testid="shipbg-pickup-result"
			data-point-id={ point.id }
			data-carrier={ point.carrier }
			onMouseDown={ event => event.preventDefault() }
			onClick={ event => choose( event, point ) }
			onMouseEnter={ () => setActive( position ) }
		>
			{ carrierIcon( point.carrier ) && <img src={ carrierIcon( point.carrier ) } alt="" width="28" height="28" /> }
			<div className="shipbg-search-option-copy">
				<span className="shipbg-search-option-name">{ highlight( point.name ) }</span>
				<span className="shipbg-search-option-address">{ pointDetailsText( point, 'search-result' ) }</span>
				<span className="shipbg-search-option-meta">{ carrierLabel( point.carrier ) }{ typeLabel && ` · ${ typeLabel }` }</span>
			</div>
		</div>;
	} );

	const renderResults = () => <div className="shipbg-search-results">
		{ query.trim().length < 2 && <p className="shipbg-search-message">{ t( 'search_hint' ) }</p> }
		{ query.trim().length >= 2 && loading && <p className="shipbg-search-message" aria-hidden="true">{ t( 'searching' ) }</p> }
		{ query.trim().length >= 2 && ! loading && error && <div className="shipbg-search-message">
			<p>{ t( 'error' ) }</p>
			<button type="button" className="shipbg-search-retry" onClick={ () => {
				input.current?.focus( { preventScroll: true } );
				onRetry();
			} }>{ t( 'search_retry' ) }</button>
		</div> }
		{ ready && ordered.length === 0 && <p className="shipbg-search-message">{ t( 'search_empty' ) }</p> }
		{ ready && grouped && local.length === 0 && elsewhere.length > 0 &&
			<p className="shipbg-search-message shipbg-search-message--local">{ formatPickupSearchCity( t( 'search_no_local' ), city ) }</p> }
		<div role="listbox" id={ listId } data-testid="shipbg-office-results" aria-label={ t( 'search_label' ) } aria-busy={ loading }>
			{ ready && local.length > 0 && <div role="group" aria-labelledby={ `${ instanceId }-local` }>
				<div id={ `${ instanceId }-local` } className="shipbg-search-group-heading" role="presentation">
					{ formatPickupSearchCity( t( 'search_local' ), city ) }
					<span aria-hidden="true">{ local.length }</span>
				</div>
				{ renderOptions( local, 0 ) }
			</div> }
			{ ready && elsewhere.length > 0 && <div role="group" aria-labelledby={ `${ instanceId }-other` }>
				<div id={ `${ instanceId }-other` } className="shipbg-search-group-heading" role="presentation">
					{ t( 'search_elsewhere' ) }
					<span aria-hidden="true">{ elsewhere.length }</span>
				</div>
				{ renderOptions( elsewhere, local.length ) }
			</div> }
			{ ready && renderOptions( flat, 0 ) }
		</div>
	</div>;

	const renderInput = () => <input
		ref={ input }
		type="text"
		role="combobox"
		className="shipbg-pickup-selector__input shipbg-finder__input shipbg-search-input"
		aria-label={ t( 'search_label' ) }
		aria-autocomplete="list"
		aria-controls={ open ? listId : undefined }
		aria-expanded={ open }
		aria-activedescendant={ open && ready && active >= 0 && active < ordered.length ? optionId( active ) : undefined }
		placeholder={ t( 'search_placeholder' ) }
		value={ query }
		autoComplete="off"
		enterKeyHint="search"
		onPointerDown={ openSearch }
		onFocus={ () => {
			if ( skipFocusOpen.current ) {
				skipFocusOpen.current = false;
			} else {
				openSearch();
			}
		} }
		onClick={ openSearch }
		onChange={ event => { openSearch(); setActive( -1 ); onQueryChange( event.target.value ); } }
		onKeyDown={ onKeyDown }
	/>;

	return <div className="shipbg-search" ref={ root } onBlur={ event => {
		if ( ! mobile && event.currentTarget.isConnected && ! event.currentTarget.contains( event.relatedTarget ) ) {
			searchOpenIntent = false;
			setOpen( false );
			setActive( -1 );
		}
	} }>
		{ mobile ? <button
			ref={ trigger }
			type="button"
			className="shipbg-finder__input shipbg-search-trigger"
			aria-label={ t( 'search_label' ) }
			aria-haspopup="dialog"
			aria-expanded={ open }
			onMouseDown={ event => event.preventDefault() }
			onClick={ openSearch }
		>{ query || t( 'search_placeholder' ) }</button> : renderInput() }
		{ open && ! mobile && <div className="shipbg-search-popup" data-side={ above ? 'top' : 'bottom' } style={ { '--sf-search-popup-height': `${ popupHeight }px` } }>{ renderResults() }</div> }
		{ open && mobile && <dialog
			ref={ dialog }
			className="shipbg-search-sheet"
			aria-labelledby={ `${ instanceId }-title` }
			style={ { '--sf-search-viewport-height': `${ viewport.height }px`, '--sf-search-viewport-top': `${ viewport.top }px` } }
			onCancel={ event => { event.preventDefault(); close(); } }
			onKeyDown={ event => {
				if ( event.key !== 'Tab' ) {
					return;
				}
				const fields = [ ...event.currentTarget.querySelectorAll( 'button, input' ) ].filter( field => ! field.disabled );
				const first = fields[ 0 ];
				const last = fields[ fields.length - 1 ];
				if ( event.shiftKey && document.activeElement === first ) {
					event.preventDefault();
					last.focus();
				} else if ( ! event.shiftKey && document.activeElement === last ) {
					event.preventDefault();
					first.focus();
				}
			} }
		>
			<div className="shipbg-search-sheet-header">
				<h3 id={ `${ instanceId }-title` }>{ t( 'select_point' ) }</h3>
				<button type="button" className="shipbg-search-close" aria-label={ t( 'search_close' ) } onClick={ close }>×</button>
			</div>
			<div className="shipbg-search-sheet-field">{ renderInput() }</div>
			{ renderResults() }
			<div className="shipbg-search-announcement" role="status" aria-live="polite" aria-atomic="true">{ announcement }</div>
		</dialog> }
		{ ! ( mobile && open ) && <div className="shipbg-search-announcement" role="status" aria-live="polite" aria-atomic="true">{ announcement }</div> }
	</div>;
}
