/**
 * Media > Generate Alt Text.
 *
 * Uses the React, translation and request libraries WordPress already loads, so
 * no third-party JavaScript ships with the plugin.
 */
const { createRoot, render, useState, useEffect, useCallback, useRef } = wp.element;
const { __, _n, sprintf } = wp.i18n;
const apiFetch = wp.apiFetch;

const PER_PAGE = 12;
const number = ( n ) => new Intl.NumberFormat( document.documentElement.lang || undefined ).format( n );
const call = ( path, data ) =>
	apiFetch( { path: `/altly/v1${ path }`, ...( data ? { method: 'POST', data } : {} ) } );

const STATUS_LABEL = {
	pending: __( 'Waiting to be sent', 'altly' ),
	sent: __( 'Being described', 'altly' ),
	failed: __( 'Could not be described', 'altly' ),
	no_text: __( 'Please write alt text', 'altly' ),
	legacy: __( 'Left over from an older version', 'altly' ),
};

function ago( seconds ) {
	if ( ! seconds ) {
		return __( 'never', 'altly' );
	}
	const minutes = Math.max( 0, Math.round( Date.now() / 60000 - seconds / 60 ) );
	const format = new Intl.RelativeTimeFormat( document.documentElement.lang || undefined, { numeric: 'auto' } );
	if ( minutes < 60 ) {
		return format.format( -minutes, 'minute' );
	}
	return minutes < 2880 ? format.format( -Math.round( minutes / 60 ), 'hour' ) : format.format( -Math.round( minutes / 1440 ), 'day' );
}

/** Two-step button: the first press explains, the second acts. */
function Confirm( { label, question, action, onConfirm, disabled, danger } ) {
	const [ open, setOpen ] = useState( false );
	const yes = useRef();
	const opener = useRef();
	useEffect( () => {
		if ( open ) {
			yes.current?.focus();
		}
	}, [ open ] );
	const close = () => {
		setOpen( false );
		setTimeout( () => opener.current?.focus() );
	};
	if ( ! open ) {
		return (
			<button type="button" ref={ opener } className="button" disabled={ disabled } onClick={ () => setOpen( true ) }>
				{ label }
			</button>
		);
	}
	return (
		<div className="altly-confirm" role="group" aria-label={ question } onKeyDown={ ( e ) => e.key === 'Escape' && close() }>
			<p>{ question }</p>
			<button
				type="button"
				ref={ yes }
				className={ danger ? 'button altly-danger' : 'button button-primary' }
				onClick={ () => {
					close();
					onConfirm();
				} }
			>
				{ action }
			</button>{ ' ' }
			<button type="button" className="button" onClick={ close }>
				{ __( 'Cancel', 'altly' ) }
			</button>
		</div>
	);
}

function Notices( { status } ) {
	return status.notices.map( ( notice ) => (
		<div key={ notice.code } className={ `notice notice-${ notice.level } inline` }>
			<p>{ notice.text }</p>
		</div>
	) );
}

function Overview( { status, busy, act } ) {
	const { queue } = status;
	const underway = queue.pending + queue.sent;
	const untouched = Math.max( 0, status.missing - underway - queue.failed - queue.no_text - queue.legacy );
	const items = [
		[ __( 'Images', 'altly' ), number( status.images ) ],
		[ __( 'Without alt text', 'altly' ), number( status.missing ) ],
		[ __( 'In progress', 'altly' ), number( underway ) ],
		[ __( 'Credits left', 'altly' ), status.credits === null ? '–' : number( status.credits ) ],
	];
	return (
		<section aria-labelledby="altly-overview">
			<h2 id="altly-overview">{ __( 'Overview', 'altly' ) }</h2>
			<dl className="altly-stats">
				{ items.map( ( [ term, value ] ) => (
					<div key={ term }>
						<dt>{ term }</dt>
						<dd>{ value }</dd>
					</div>
				) ) }
			</dl>
			{ status.moved_from && (
				<p>
					<button type="button" className="button button-primary" disabled={ busy } onClick={ () => act( '/settings', { confirm_address: true }, () => __( 'Address confirmed. Altly is working again.', 'altly' ) ) }>
						{ /* translators: %s: address of this site. */ }
						{ sprintf( __( '%s is the live site', 'altly' ), status.site ) }
					</button>
				</p>
			) }
			{ status.unsupported > 0 && (
				<p>
					{ sprintf(
						/* translators: %s: number of images. */
						_n( '%s image in another format, such as WebP or GIF, has no alt text. Altly cannot describe it.', '%s images in other formats, such as WebP or GIF, have no alt text. Altly cannot describe them.', status.unsupported, 'altly' ),
						number( status.unsupported )
					) }
				</p>
			) }
			<p>
				{ status.auto
					? __( 'New JPG and PNG uploads get alt text automatically. Text a person wrote is never changed.', 'altly' )
					: __( 'Automatic alt text is switched off. You can turn it on under Settings.', 'altly' ) }{ ' ' }
				{ sprintf(
					/* translators: 1 and 2: times such as "5 minutes ago". */
					__( 'Last check: %1$s. Last answer from Altly: %2$s.', 'altly' ),
					ago( status.last_run ),
					ago( status.last_ok )
				) }
			</p>
			<div className="altly-actions">
				{ untouched > 0 && status.key.set && (
					<Confirm
						label={ __( 'Describe existing images', 'altly' ) }
						question={ sprintf(
							/* translators: 1: number of images, 2: number of credits. */
							_n(
								'Describe %1$s image without alt text? This uses up to %2$s credits.',
								'Describe %1$s images without alt text? This uses up to %2$s credits.',
								untouched,
								'altly'
							),
							number( untouched ),
							number( untouched * status.cost )
						) }
						action={ __( 'Start', 'altly' ) }
						disabled={ busy }
						onConfirm={ () =>
							act( '/queue', { all: true }, ( r ) =>
								/* translators: %s: number of images. */
								sprintf( _n( '%s image added.', '%s images added.', r.added, 'altly' ), number( r.added ) )
							)
						}
					/>
				) }
				{ status.key.set && (
					<button
						type="button"
						className="button"
						disabled={ busy }
						onClick={ () =>
							act( '/run', {}, ( r ) =>
								sprintf(
									/* translators: 1: images sent, 2: alt texts saved. */
									__( 'Checked. %1$s sent, %2$s alt texts saved.', 'altly' ),
									number( r.sent ),
									number( r.saved )
								)
							)
						}
					>
						{ __( 'Check now', 'altly' ) }
					</button>
				) }
				{ queue.failed + queue.no_text > 0 && (
					<button type="button" className="button" disabled={ busy } onClick={ () => act( '/retry', {}, () => __( 'Trying again.', 'altly' ) ) }>
						{ __( 'Try failed images again', 'altly' ) }
					</button>
				) }
				{ queue.pending > 0 && (
					<Confirm
						label={ __( 'Stop waiting images', 'altly' ) }
						question={ __( 'Remove images that have not been sent yet? You can add them again later.', 'altly' ) }
						action={ __( 'Remove', 'altly' ) }
						disabled={ busy }
						onConfirm={ () => act( '/clear-queue', {}, () => __( 'Waiting images removed.', 'altly' ) ) }
					/>
				) }
			</div>
		</section>
	);
}

function Recovery( { status, busy, act } ) {
	const [ plan, setPlan ] = useState( null );
	if ( ! status.queue.legacy ) {
		return null;
	}
	return (
		<section aria-labelledby="altly-recovery">
			<h2 id="altly-recovery">{ __( 'Images left over from an older version', 'altly' ) }</h2>
			<p>{ __( 'An older version of this plugin sent these images, but the alt text never came back. Check first what recovering them would do; nothing changes until you confirm.', 'altly' ) }</p>
			<div className="altly-actions">
				<button type="button" className="button" disabled={ busy } onClick={ () => act( '/recover', { dry_run: true }, () => __( 'Check finished. See the result below.', 'altly' ), setPlan ) }>
					{ __( 'Check what would happen', 'altly' ) }
				</button>
				{ plan && (
					<Confirm
						label={ __( 'Recover images', 'altly' ) }
						question={ __( 'Recover these images now?', 'altly' ) }
						action={ __( 'Recover', 'altly' ) }
						disabled={ busy }
						onConfirm={ () => {
							setPlan( null );
							act( '/recover', { dry_run: false }, ( r ) =>
								sprintf(
									/* translators: 1: alt texts collected, 2: images queued. */
									__( '%1$s alt texts collected, %2$s images queued.', 'altly' ),
									number( r.collected ),
									number( r.to_send )
								)
							);
						} }
					/>
				) }
			</div>
			{ plan && (
				<ul className="ul-disc">
					{ /* translators: %s: number of images. */ }
					<li>{ sprintf( __( 'Alt text that already exists and can be collected for free: %s', 'altly' ), number( plan.collected ) ) }</li>
					{ /* translators: 1: number of images, 2: number of credits. */ }
					<li>{ sprintf( __( 'Images to send again: %1$s, using up to %2$s credits', 'altly' ), number( plan.to_send ), number( plan.credits_needed ) ) }</li>
					{ plan.credits !== null && (
						/* translators: %s: number of credits. */
						<li>{ sprintf( __( 'Credits in the account: %s', 'altly' ), number( plan.credits ) ) }</li>
					) }
				</ul>
			) }
		</section>
	);
}

function Images( { refresh, busy, act } ) {
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const heading = useRef();
	useEffect( () => {
		let current = true;
		call( `/images?page=${ page }&per_page=${ PER_PAGE }` ).then(
			( result ) => current && setData( result ),
			() => current && setData( { items: [], total: 0, error: true } )
		);
		return () => {
			current = false;
		};
	}, [ page, refresh ] );
	const pages = data ? Math.max( 1, Math.ceil( data.total / PER_PAGE ) ) : 1;
	const go = ( to ) => {
		setPage( to );
		heading.current?.focus();
	};
	return (
		<section aria-labelledby="altly-images">
			<h2 id="altly-images" ref={ heading } tabIndex="-1">
				{ __( 'Images without alt text', 'altly' ) }
			</h2>
			{ ! data && <p>{ __( 'Loading…', 'altly' ) }</p> }
			{ data?.error && <p>{ __( 'The list could not be loaded. Please reload the page.', 'altly' ) }</p> }
			{ data && ! data.error && data.total === 0 && <p>{ __( 'Every JPG and PNG in the media library has alt text.', 'altly' ) }</p> }
			{ data?.items.length > 0 && (
				<ul className="altly-grid">
					{ data.items.map( ( image ) => (
						<li key={ image.id }>
							<img src={ image.thumb } alt="" loading="lazy" width="150" height="150" />
							<a href={ image.edit }>{ image.file || image.title }</a>
							<span className={ `altly-status altly-status-${ image.status || 'none' }` }>{ STATUS_LABEL[ image.status ] || __( 'Not sent', 'altly' ) }</span>
							{ image.reason && <span>{ image.reason }</span> }
							{ ! image.status && (
								<button type="button" className="button button-small" disabled={ busy } onClick={ () => act( '/queue', { ids: [ image.id ] }, () => __( 'Image added.', 'altly' ) ) }>
									{ __( 'Describe', 'altly' ) }
									{ /* translators: %s: file name. */ }
									<span className="screen-reader-text"> { image.file }</span>
								</button>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ pages > 1 && (
				<nav className="altly-actions" aria-label={ __( 'Pages of images', 'altly' ) }>
					<button type="button" className="button" disabled={ page <= 1 } onClick={ () => go( page - 1 ) }>
						{ __( 'Previous', 'altly' ) }
					</button>
					{ /* translators: 1: current page, 2: number of pages. */ }
					<span>{ sprintf( __( 'Page %1$s of %2$s', 'altly' ), number( page ), number( pages ) ) }</span>
					<button type="button" className="button" disabled={ page >= pages } onClick={ () => go( page + 1 ) }>
						{ __( 'Next', 'altly' ) }
					</button>
				</nav>
			) }
		</section>
	);
}

function SettingsForm( { status, busy, act } ) {
	const [ key, setKey ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const field = useRef();
	const { key: stored } = status;
	const sources = {
		constant: __( 'wp-config.php', 'altly' ),
		pantheon: __( 'Pantheon Secrets', 'altly' ),
		environment: __( 'the server environment', 'altly' ),
		filter: __( 'custom code', 'altly' ),
	};
	const save = ( event ) => {
		event.preventDefault();
		setError( '' );
		if ( ! key.trim() ) {
			setError( __( 'Enter an API key first.', 'altly' ) );
			field.current?.focus();
			return;
		}
		act( '/settings', { key }, () => __( 'API key checked and saved.', 'altly' ), () => setKey( '' ), ( message ) => {
			setError( message );
			field.current?.focus();
		} );
	};
	return (
		<section aria-labelledby="altly-settings">
			<h2 id="altly-settings">{ __( 'Settings', 'altly' ) }</h2>
			{ stored.locked ? (
				/* translators: %s: where the key is set, for example "wp-config.php". */
				<p>{ sprintf( __( 'The API key is set in %s and managed in code.', 'altly' ), sources[ stored.source ] ) }</p>
			) : (
				<form onSubmit={ save } noValidate>
					<p>
						<label htmlFor="altly-key">{ stored.set ? __( 'Replace the API key', 'altly' ) : __( 'API key', 'altly' ) }</label>
						<br />
						<input
							id="altly-key"
							ref={ field }
							type="password"
							className="regular-text"
							autoComplete="off"
							value={ key }
							aria-describedby={ error ? 'altly-key-error altly-key-help' : 'altly-key-help' }
							aria-invalid={ error ? 'true' : undefined }
							onChange={ ( e ) => setKey( e.target.value ) }
						/>{ ' ' }
						<button type="submit" className="button button-primary" disabled={ busy }>
							{ __( 'Save key', 'altly' ) }
						</button>
					</p>
					{ error && (
						<p id="altly-key-error" className="altly-error">
							{ error }
						</p>
					) }
					<p id="altly-key-help" className="description">
						{ stored.set
							? /* translators: %s: last four characters of the key. */
							  sprintf( __( 'A key ending in %s is saved.', 'altly' ), stored.last4 )
							: __( 'You can create a key in your Altly account.', 'altly' ) }{ ' ' }
						<a href="https://app.altly.io/">{ __( 'Go to your Altly account', 'altly' ) }</a>
					</p>
					{ stored.set && (
						<Confirm
							label={ __( 'Remove key', 'altly' ) }
							question={ __( 'Remove the API key? New images will stop getting alt text.', 'altly' ) }
							action={ __( 'Remove', 'altly' ) }
							danger
							disabled={ busy }
							onConfirm={ () => act( '/settings', { remove_key: true }, () => __( 'API key removed.', 'altly' ) ) }
						/>
					) }
				</form>
			) }
			<fieldset disabled={ busy }>
				<legend>{ __( 'New images', 'altly' ) }</legend>
				<label>
					<input type="checkbox" checked={ status.auto } onChange={ ( e ) => act( '/settings', { auto: e.target.checked }, () => __( 'Saved.', 'altly' ) ) } />{ ' ' }
					{ __( 'Write alt text automatically', 'altly' ) }
				</label>
			</fieldset>
			<fieldset disabled={ busy }>
				<legend>{ __( 'Speed', 'altly' ) }</legend>
				{ [
					[ 'instant', __( 'Instant: a few minutes, 3 credits per image', 'altly' ) ],
					[ 'relaxed', __( 'Relaxed: up to a day, 1 credit per image', 'altly' ) ],
				].map( ( [ value, label ] ) => (
					<label key={ value }>
						<input type="radio" name="altly-mode" checked={ status.mode === value } onChange={ () => act( '/settings', { mode: value }, () => __( 'Saved.', 'altly' ) ) } /> { label }
					</label>
				) ) }
			</fieldset>
			<h3>{ __( 'Remove alt text written by Altly', 'altly' ) }</h3>
			<p>{ __( 'Removes only text that Altly wrote and nobody has edited since. Text from people, and from versions before 1.2.0, stays.', 'altly' ) }</p>
			<ClearGenerated busy={ busy } act={ act } />
		</section>
	);
}

function ClearGenerated( { busy, act } ) {
	const [ count, setCount ] = useState( null );
	return (
		<div className="altly-actions">
			<button type="button" className="button" disabled={ busy } onClick={ () => act( '/clear-generated', { dry_run: true }, ( r ) =>
				/* translators: %s: number of images. */
				sprintf( _n( '%s image has unedited text by Altly.', '%s images have unedited text by Altly.', r.count, 'altly' ), number( r.count ) ), ( r ) => setCount( r.count ) ) }>
				{ __( 'Count them', 'altly' ) }
			</button>
			{ count > 0 && (
				<Confirm
					label={ __( 'Remove text', 'altly' ) }
					/* translators: %s: number of images. */
					question={ sprintf( _n( 'Remove the alt text of %s image? This cannot be undone.', 'Remove the alt text of %s images? This cannot be undone.', count, 'altly' ), number( count ) ) }
					action={ __( 'Remove text', 'altly' ) }
					danger
					disabled={ busy }
					onConfirm={ () => {
						setCount( null );
						// The site works in short steps, so that no request takes long.
						const step = ( r ) => r?.remaining && act( '/clear-generated', { dry_run: false }, () => __( 'Alt text removed.', 'altly' ), step );
						act( '/clear-generated', { dry_run: false }, () => __( 'Alt text removed.', 'altly' ), step );
					} }
				/>
			) }
		</div>
	);
}

function App() {
	const [ status, setStatus ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( null );
	const [ refresh, setRefresh ] = useState( 0 );

	const load = useCallback(
		() =>
			call( '/status' ).then( setStatus, ( e ) =>
				setMessage( { error: true, text: e.message || __( 'The status could not be loaded. Please reload the page.', 'altly' ) } )
			),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	// Follow work in progress, but only while the tab is in view.
	const underway = status ? status.queue.pending + status.queue.sent : 0;
	useEffect( () => {
		if ( ! underway ) {
			return undefined;
		}
		const timer = setInterval( () => ! document.hidden && load().then( () => setRefresh( ( n ) => n + 1 ) ), 20000 );
		return () => clearInterval( timer );
	}, [ underway, load ] );

	const act = async ( path, data, say, then, onError ) => {
		setBusy( true );
		setMessage( null );
		try {
			const result = await call( path, data );
			then?.( result );
			setMessage( { text: say( result ) } );
			await load();
			setRefresh( ( n ) => n + 1 );
		} catch ( e ) {
			const text = e.message || __( 'Something went wrong. Please try again.', 'altly' );
			onError ? onError( text ) : setMessage( { error: true, text } );
		}
		setBusy( false );
	};

	return (
		<div className="altly" aria-busy={ busy }>
			{ /* Always present, so that screen readers announce what appears in it. */ }
			<div role="status" className="altly-live">
				{ busy && <p>{ __( 'Working…', 'altly' ) }</p> }
				{ message && (
					<div className={ `notice notice-${ message.error ? 'error' : 'success' } inline` }>
						<p>{ message.text }</p>
					</div>
				) }
			</div>
			{ ! status && ! message && <p>{ __( 'Loading…', 'altly' ) }</p> }
			{ status && (
				<>
					<Notices status={ status } />
					<Overview status={ status } busy={ busy } act={ act } />
					<Recovery status={ status } busy={ busy } act={ act } />
					<SettingsForm status={ status } busy={ busy } act={ act } />
					<Images refresh={ refresh } busy={ busy } act={ act } />
				</>
			) }
		</div>
	);
}

const root = document.getElementById( 'altly-app' );
if ( root ) {
	createRoot ? createRoot( root ).render( <App /> ) : render( <App />, root );
}
