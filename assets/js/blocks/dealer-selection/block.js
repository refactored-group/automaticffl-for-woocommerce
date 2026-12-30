/**
 * FFL Dealer Selection — Frontend Component
 *
 * Renders inside the WooCommerce shipping address inner-block as a
 * forced child block. Returns null for non-FFL carts. On dealer pick
 * it uses the map's resolved shipping recipient when present,
 * otherwise keeps customer names. It restores the customer's original
 * address as billing if "use shipping as billing" was on, and adds a
 * body class that drives the CSS rules hiding non-name shipping fields.
 */

import { useState, useEffect, useLayoutEffect, useCallback, useRef, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { CART_STORE_KEY } from '@woocommerce/block-data';
import { getSetting } from '@woocommerce/settings';
import DealerModal from './components/DealerModal';
import SelectedDealerCard from './components/SelectedDealerCard';
import MixedCartNotice from './components/MixedCartNotice';

const ammoDestination = require( '../../ammo-destination' );
const destinationEntry = require( '../../ammo-destination-entry' );

// Survives React remounts caused by WC re-rendering the checkout tree.
let persistedAmmoFflLocked = false;
let persistedDealer = null;
// Snapshot of the customer's pre-dealer shipping so we can restore it
// as billing when a dealer pick flips "use shipping as billing" off.
let persistedCustomerAddress = null;
let persistedAmmoDestinationEdit = destinationEntry.createEditState();

const BODY_CLASS_FFL_REQUIRED = 'automaticffl-ffl-required';
const BODY_CLASS_MANAGED_RECIPIENT = 'automaticffl-managed-recipient';

const cleanName = ( name ) => typeof name === 'string' ? name.trim() : '';
const getRecipient = ( first, last ) => first && last ? { first_name: first, last_name: last } : null;
const getMapRecipient = ( dealer ) => getRecipient( cleanName( dealer?.firstName ), cleanName( dealer?.lastName ) );

const getDealerExtensionData = ( dealer = {} ) => ( {
	fflDealerId: dealer.id ? String( dealer.id ) : '',
	fflLicense: dealer.fflID || '',
	fflExpirationDate: dealer.expirationDate || '',
	fflUuid: dealer.uuid || '',
	fflCompanyName: dealer.company || '',
	fflRecipientFirstName: cleanName( dealer.firstName ),
	fflRecipientLastName: cleanName( dealer.lastName ),
	fflDealerAddress1: dealer.address1 || '',
	fflDealerAddress2: dealer.address2 || '',
	fflDealerCity: dealer.city || '',
	fflDealerState: dealer.stateOrProvinceCode || '',
	fflDealerPostcode: dealer.postalCode || '',
	fflDealerCountry: dealer.countryCode || '',
	fflDealerPhone: dealer.phone || '',
} );

// Use the same destination on selection and when Woo copies billing over shipping.
const getDealerShipping = ( dealer, companyRequired ) => {
	const destination = ammoDestination.toWooCommerce(
		dealer.fflDealerCountry || 'US',
		dealer.fflDealerState || ''
	);
	const recipient = getRecipient( dealer.fflRecipientFirstName, dealer.fflRecipientLastName );
	return {
		...recipient,
		company: dealer.fflCompanyName || ( companyRequired && recipient
			? `${ recipient.first_name } ${ recipient.last_name }` : '' ),
		address_1: dealer.fflDealerAddress1 || '',
		address_2: dealer.fflDealerAddress2 || '',
		city: dealer.fflDealerCity || '',
		state: destination.state,
		postcode: dealer.fflDealerPostcode || '',
		country: destination.country,
		phone: dealer.fflDealerPhone || '',
	};
};

const getSettings = () => {
	let settings = getSetting( 'automaticffl_data', null );

	if ( ! settings && typeof window !== 'undefined' && window.automaticfflBlocksData ) {
		settings = window.automaticfflBlocksData;
	}

	settings = settings || {};

	return {
		isFflCart: settings.isFflCart || false,
		hasFflProducts: settings.hasFflProducts || false,
		isMixedCart: settings.isMixedCart || false,
		iframeUrl: settings.iframeUrl || '',
		allowedOrigins: settings.allowedOrigins || [],
		userName: settings.userName || { first_name: '', last_name: '' },
		isConfigured: settings.isConfigured || false,
		useGenericFflRecipientName: settings.useGenericFflRecipientName === true,
		companyRequired: settings.companyRequired === true,
		hasFirearms: settings.hasFirearms || false,
		hasAmmo: settings.hasAmmo || false,
		isAmmoOnly: settings.isAmmoOnly || false,
		isAmmoEnabled: settings.isAmmoEnabled || false,
		ammoRestrictedStates: settings.ammoRestrictedStates || [],
		isApiAvailable: settings.isApiAvailable !== false,
		usStates: settings.usStates || {},
		isAmmoRegularMixed: settings.isAmmoRegularMixed || false,
		isFirearmsRegularMixed: settings.isFirearmsRegularMixed || false,
		selectedAmmoState: settings.selectedAmmoState || '',
		cartUrl: settings.cartUrl || '',
		checkoutUrl: settings.checkoutUrl || '',
		fflItemCount: settings.fflItemCount || 0,
		regularItemCount: settings.regularItemCount || 0,
		hasSavedItems: settings.hasSavedItems || false,
		savedItemsCount: settings.savedItemsCount || 0,
		i18n: settings.i18n || {},
		ammoDestinationEdit: settings.ammoDestinationEdit || { required: false },
	};
};

const ApiUnavailableNotice = ( { onDismiss } ) => (
	<div className="automaticffl-unavailable-notice">
		<div className="wc-block-components-notices">
			<div className="wc-block-components-notice-banner is-info automaticffl-unavailable-message">
				<svg
					xmlns="http://www.w3.org/2000/svg"
					viewBox="0 0 24 24"
					width="24"
					height="24"
					aria-hidden="true"
					focusable="false"
				>
					<path d="M12 3.2c-4.8 0-8.8 3.9-8.8 8.8 0 4.8 3.9 8.8 8.8 8.8 4.8 0 8.8-3.9 8.8-8.8 0-4.8-4-8.8-8.8-8.8zm0 16c-4 0-7.2-3.2-7.2-7.2C4.8 8 8 4.8 12 4.8s7.2 3.2 7.2 7.2c0 4-3.2 7.2-7.2 7.2zM11 8h2v6h-2V8zm0 8h2v2h-2v-2z" />
				</svg>
				<div className="wc-block-components-notice-banner__content">
					<p><strong>{ __( 'Automatic FFL Unavailable', 'automaticffl-for-wc' ) }</strong></p>
					<p>{ __( 'Please contact our store after placing an order.', 'automaticffl-for-wc' ) }</p>
					<button
						type="button"
						className="wc-block-components-button wp-element-button"
						onClick={ onDismiss }
					>
						{ __( 'OK', 'automaticffl-for-wc' ) }
					</button>
				</div>
			</div>
		</div>
	</div>
);

const Block = () => {
	const settings = getSettings();
	const liveCart = useSelect( ( select ) => select( CART_STORE_KEY ).getCartData?.()?.extensions?.automaticffl, [] );
	const fflCount = liveCart?.fflItemCount ?? settings.fflItemCount;
	const regularCount = liveCart?.regularItemCount ?? settings.regularItemCount;

	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const [ selectedDealer, setSelectedDealer ] = useState( persistedDealer );
	const selectedDealerRef = useRef( persistedDealer );
	const [ noticeDismissed, setNoticeDismissed ] = useState( false );
	const [ ammoFflLocked, setAmmoFflLocked ] = useState( persistedAmmoFflLocked );
	const editSettings = settings.ammoDestinationEdit;
	if ( editSettings.required && persistedAmmoDestinationEdit.customerId !== editSettings.customerId ) {
		persistedAmmoDestinationEdit = destinationEntry.createEditState( editSettings.customerId );
	}
	const [ destinationFresh, setDestinationFresh ] = useState( persistedAmmoDestinationEdit.fresh );
	const [ accountAddressReady, setAccountAddressReady ] = useState(
		! editSettings.required || persistedAmmoDestinationEdit.accountRestored
	);

	const { setShippingAddress, setBillingAddress } = useDispatch( CART_STORE_KEY );
	const customerData = useSelect( ( select ) => select( CART_STORE_KEY ).getCustomerData?.() || {}, [] );
	const customerShippingAddress = customerData.shippingAddress || {};
	const prefersCollection = useSelect( ( select ) => !! select( 'wc/store/checkout' )?.prefersCollection?.(), [] );
	const editingShippingAddress = useSelect( ( select ) => !! select( 'wc/store/checkout' )?.getEditingShippingAddress?.(), [] );
	const invalidAddressFields = useSelect( ( select ) => {
		const validation = select( 'wc/store/validation' );
		return destinationEntry.requiredFor( editSettings, customerShippingAddress.country || '' ).filter( ( field ) => {
			const key = `shipping_${ field }`;
			return !! validation?.getValidationError?.( key )?.message;
		} ).join( '|' );
	}, [ editSettings, customerShippingAddress.country ] );
	const validationErrors = useMemo( () => invalidAddressFields.split( '|' ).filter( Boolean ).reduce( ( errors, field ) => {
		errors[ `shipping_${ field }` ] = true;
		return errors;
	}, {} ), [ invalidAddressFields ] );
	const shippingCountry = customerShippingAddress.country || '';
	const shippingState = customerShippingAddress.state || '';
	const destination = ammoDestination.resolve( shippingCountry, shippingState, Object.keys( settings.usStates ) );
	// A restricted state can be known before a fresh address is complete.
	// Never wait for shopper names that the dealer selection will supply.
	const restrictedAmmo = settings.isAmmoOnly && settings.isAmmoEnabled &&
		destination !== '' && settings.ammoRestrictedStates.includes( destination );
	const storeSuppliesNames = settings.useGenericFflRecipientName && settings.isApiAvailable && settings.isConfigured &&
		! prefersCollection && ! settings.isMixedCart && ( settings.hasFirearms || restrictedAmmo || ammoFflLocked );
	const destinationReady = prefersCollection || ! editSettings.required || (
		accountAddressReady && (
			! destinationFresh || destinationEntry.isComplete(
				customerShippingAddress,
				editSettings,
				validationErrors,
				'shipping',
				storeSuppliesNames
			)
		)
	);

	const recipient = getMapRecipient( selectedDealer );
	const shippingName = recipient || {
		first_name: customerShippingAddress.first_name || '',
		last_name: customerShippingAddress.last_name || '',
	};

	const shippingDestination = ! prefersCollection && ( destinationReady || ammoFflLocked ) ? destination : '';
	const requiresFfl = restrictedAmmo && shippingDestination !== '';

	const fflStatusRef = useRef( { required: false, selected: false, isAmmoOnly: false } );

	useEffect( () => { persistedAmmoFflLocked = ammoFflLocked; }, [ ammoFflLocked ] );
	useEffect( () => { persistedDealer = selectedDealer; }, [ selectedDealer ] );

	// FR-4: toggle the body class that drives the hide-fields CSS. Firearm
	// checkout keeps its established lock. Ammunition leaves the native
	// editor usable until a dealer is actually selected.
	const isFflRequiredForDisplay =
		( settings.hasFirearms && ! settings.isMixedCart ) ||
		( settings.isAmmoOnly && settings.isAmmoEnabled && ammoFflLocked && !! selectedDealer );
	const hasManagedRecipient = storeSuppliesNames || ( isFflRequiredForDisplay && !! recipient );
	useLayoutEffect( () => {
		document.body.classList.toggle( BODY_CLASS_FFL_REQUIRED, isFflRequiredForDisplay );
		document.body.classList.toggle( BODY_CLASS_MANAGED_RECIPIENT, hasManagedRecipient );
		return () => {
			document.body.classList.remove( BODY_CLASS_FFL_REQUIRED, BODY_CLASS_MANAGED_RECIPIENT );
		};
	}, [ isFflRequiredForDisplay, hasManagedRecipient ] );

	/**
	 * Set extension data for the Store API checkout request.
	 *
	 * Tries the public setExtensionData (WC 8.9+); falls back to the
	 * internal __internalSetExtensionData on older versions.
	 */
	const setExtensionData = useCallback( ( namespace, data ) => {
		try {
			const checkoutStore = wp.data.dispatch( 'wc/store/checkout' );
			if ( checkoutStore && typeof checkoutStore.setExtensionData === 'function' ) {
				checkoutStore.setExtensionData( namespace, data );
			} else if ( checkoutStore && typeof checkoutStore.__internalSetExtensionData === 'function' ) {
				checkoutStore.__internalSetExtensionData( namespace, data );
			}
		} catch ( e ) {
			// eslint-disable-next-line no-console
			console.error( 'AutomaticFFL: Could not set extension data', e );
		}
	}, [] );

	// The full checkout page request restores WooCommerce's session-backed
	// customer from persistent account shipping before the cart is hydrated.
	// Finish the page-local reset here without launching a competing customer
	// request that can race WooCommerce's own initial cart lifecycle.
	useEffect( () => {
		if ( ! editSettings.required || persistedAmmoDestinationEdit.accountRestored || prefersCollection ) {
			return;
		}

		persistedAmmoDestinationEdit.accountRestored = true;
		persistedAmmoDestinationEdit.fresh = false;
		persistedAmmoDestinationEdit.ready = true;
		persistedAmmoDestinationEdit.previousEditing = editingShippingAddress;
		persistedDealer = null;
		persistedAmmoFflLocked = false;
		persistedCustomerAddress = null;
		selectedDealerRef.current = null;
		setSelectedDealer( null );
		setAmmoFflLocked( false );
		setDestinationFresh( false );
		setExtensionData( 'automaticffl', getDealerExtensionData() );
		setAccountAddressReady( true );
	}, [
		editSettings.required,
		editingShippingAddress,
		prefersCollection,
		setExtensionData,
	] );

	// WooCommerce owns the native saved-address card and its Edit action. A
	// collapsed-to-editing transition starts a fresh cart-local destination;
	// no account/customer endpoint is called.
	useEffect( () => {
		if ( ! editSettings.required || ! accountAddressReady ) {
			return;
		}

		const wasEditing = persistedAmmoDestinationEdit.previousEditing;
		persistedAmmoDestinationEdit.previousEditing = editingShippingAddress;

		if ( false !== wasEditing || ! editingShippingAddress || prefersCollection ) {
			return;
		}

		persistedAmmoDestinationEdit.fresh = true;
		persistedAmmoDestinationEdit.ready = false;
		setDestinationFresh( true );
		// Native Edit preserves names. Restore the shopper's before dropping the snapshot.
		const editAddress = getMapRecipient( selectedDealerRef.current ) && persistedCustomerAddress
			? { ...customerShippingAddress, first_name: persistedCustomerAddress.first_name, last_name: persistedCustomerAddress.last_name }
			: customerShippingAddress;
		persistedDealer = null;
		persistedAmmoFflLocked = false;
		persistedCustomerAddress = null;
		selectedDealerRef.current = null;
		setSelectedDealer( null );
		setAmmoFflLocked( false );
		setExtensionData( 'automaticffl', getDealerExtensionData() );
		setShippingAddress(
			destinationEntry.blankForEdit(
				editAddress,
				editSettings.physicalFields || []
			)
		);
	}, [
		editSettings.required,
		editSettings.physicalFields,
		accountAddressReady,
		editingShippingAddress,
		prefersCollection,
		customerShippingAddress,
		setExtensionData,
		setShippingAddress,
	] );

	useEffect( () => {
		if ( editSettings.required && destinationFresh ) {
			persistedAmmoDestinationEdit.ready = destinationReady;
		}
	}, [ editSettings.required, destinationFresh, destinationReady ] );

	/**
	 * FR-4a: when a dealer is selected and "use shipping as billing"
	 * is currently on, mirror the customer's pre-dealer address into
	 * billing and flip the toggle off so billing fields render.
	 *
	 * __internalSetUseShippingAsBilling is the only API for the toggle.
	 * Wrapped in try/catch with no-op fallback if WC removes/renames it
	 * — same defensive pattern as setExtensionData above.
	 */
	const restoreCustomerBillingIfNeeded = useCallback( ( customerAddress ) => {
		try {
			const checkoutSelect = wp.data.select( 'wc/store/checkout' );
			const usingShippingForBilling = checkoutSelect?.getUseShippingAsBilling?.();
			if ( ! usingShippingForBilling ) {
				return;
			}
			if ( customerAddress ) {
				setBillingAddress( customerAddress );
			}
			const checkoutDispatch = wp.data.dispatch( 'wc/store/checkout' );
			if ( typeof checkoutDispatch?.__internalSetUseShippingAsBilling === 'function' ) {
				checkoutDispatch.__internalSetUseShippingAsBilling( false );
			}
		} catch ( e ) {
			// eslint-disable-next-line no-console
			console.error( 'AutomaticFFL: Could not restore customer billing', e );
		}
	}, [ setBillingAddress ] );

	// Billing-only Woo forms copy billing into shipping on each input change.
	// Correct the store synchronously, before its debounced/blur-triggered push.
	useEffect( () => {
		if ( ! getSetting( 'forcedBillingAddress', false ) || settings.isMixedCart ||
			! ( settings.hasFirearms || ( settings.isAmmoOnly && settings.isAmmoEnabled ) ) ) {
			return;
		}

		return wp.data.subscribe( () => {
			const cart = wp.data.select( CART_STORE_KEY );
			const checkout = wp.data.select( 'wc/store/checkout' );
			const dealer = checkout.getExtensionData?.()?.automaticffl;
			const live = cart.getCartData?.()?.extensions?.automaticffl;
			if ( ! dealer?.fflLicense || ! cart.getNeedsShipping?.() || checkout.prefersCollection?.() ||
				live?.fflItemCount === 0 || live?.isFirearmsRegularMixed || live?.isAmmoRegularMixed ) {
				return;
			}
			const { shippingAddress = {}, billingAddress = {} } = cart.getCustomerData();
			// Let the existing ammo reset observe an unrestricted customer state.
			const billingDestination = ammoDestination.resolve(
				billingAddress.country,
				billingAddress.state,
				Object.keys( settings.usStates )
			);
			if ( settings.isAmmoOnly && ! settings.ammoRestrictedStates.includes( billingDestination ) ) {
				return;
			}
			// Read current extension data so dealer changes/clears take effect immediately.
			const destination = getDealerShipping( dealer, settings.companyRequired );
			if ( Object.keys( destination ).some( ( key ) => ( shippingAddress[ key ] || '' ) !== destination[ key ] ) ) {
				// Leave customer-managed names and additional fields alone.
				setShippingAddress( destination );
			}
		} );
	}, [ settings.hasFirearms, settings.isMixedCart, settings.isAmmoOnly, settings.isAmmoEnabled, settings.ammoRestrictedStates, settings.usStates, settings.companyRequired, setShippingAddress ] );

	const handleDealerSelect = useCallback(
		( dealer ) => {
			// Snapshot the customer's pre-dealer shipping for billing restoration.
			const customerData = wp.data.select( CART_STORE_KEY ).getCustomerData?.() || {};
			const currentShipping = customerData.shippingAddress || {};
			const customerAddress = persistedCustomerAddress || {
				first_name: currentShipping.first_name || '',
				last_name: currentShipping.last_name || '',
				company: currentShipping.company || '',
				address_1: currentShipping.address_1 || '',
				address_2: currentShipping.address_2 || '',
				city: currentShipping.city || '',
				state: currentShipping.state || '',
				postcode: currentShipping.postcode || '',
				country: currentShipping.country || 'US',
				phone: currentShipping.phone || '',
			};
			const personalNames = getMapRecipient( selectedDealerRef.current ) ? customerAddress : currentShipping;
			persistedCustomerAddress = customerAddress;

			// Store subscribers can render the new shipping address before React
			// commits selectedDealer. Keep the reset guard on the current dealer.
			selectedDealerRef.current = dealer;
			setSelectedDealer( dealer );
			setIsModalOpen( false );

			if ( settings.isAmmoOnly && settings.isAmmoEnabled && ! ammoFflLocked ) {
				setAmmoFflLocked( true );
			}

			const extension = getDealerExtensionData( dealer );
			restoreCustomerBillingIfNeeded( customerAddress );
			setExtensionData( 'automaticffl', extension );
			setShippingAddress( {
				first_name: personalNames.first_name || '',
				last_name: personalNames.last_name || '',
				...getDealerShipping( extension, settings.companyRequired ),
			} );
		},
		[
			setExtensionData,
			setShippingAddress,
			restoreCustomerBillingIfNeeded,
			settings.companyRequired,
			settings.isAmmoOnly,
			settings.isAmmoEnabled,
			ammoFflLocked,
		]
	);

	useEffect( () => {
		const validationStore = wp?.data?.dispatch?.( 'wc/store/validation' );
		if ( ! validationStore ) {
			return;
		}

		const { setValidationErrors, clearValidationError } = validationStore;
		const AMMO_REGULAR_ERROR_ID = 'automaticffl-ammo-regular-blocked';
		const FFL_REQUIRED_ERROR_ID = 'automaticffl-ffl-required';

		const isFflRequired = () => {
			if ( settings.hasFirearms && ! settings.isMixedCart ) {
				return true;
			}
			if ( settings.isAmmoOnly && settings.isAmmoEnabled && ( ammoFflLocked || requiresFfl ) ) {
				return true;
			}
			return false;
		};

		const isAmmoRegularBlocked = () => {
			if ( settings.isAmmoRegularMixed && settings.isAmmoEnabled && shippingDestination ) {
				return settings.ammoRestrictedStates.includes( shippingDestination );
			}
			return false;
		};

		if ( isAmmoRegularBlocked() ) {
			setValidationErrors( {
				[ AMMO_REGULAR_ERROR_ID ]: {
					message: __( 'Please modify your cart to continue.', 'automaticffl-for-wc' ),
					hidden: true,
				},
			} );
		} else {
			clearValidationError( AMMO_REGULAR_ERROR_ID );
		}

		if ( isFflRequired() && ! selectedDealer ) {
			setValidationErrors( {
				[ FFL_REQUIRED_ERROR_ID ]: {
					message: settings.isAmmoOnly
						? ( settings.i18n?.selectDealerAmmoRequired || __( 'Please select an FFL dealer. Your state requires ammunition to be shipped to a licensed dealer.', 'automaticffl-for-wc' ) )
						: ( settings.i18n?.selectDealerBeforeOrder || __( 'Please select an FFL dealer before placing your order.', 'automaticffl-for-wc' ) ),
					hidden: true,
				},
			} );
		} else {
			clearValidationError( FFL_REQUIRED_ERROR_ID );
		}

		return () => {
			if ( validationStore ) {
				clearValidationError( AMMO_REGULAR_ERROR_ID );
				clearValidationError( FFL_REQUIRED_ERROR_ID );
			}
		};
	}, [
		selectedDealer,
		settings.hasFirearms,
		settings.isMixedCart,
		settings.isAmmoOnly,
		settings.isAmmoEnabled,
		requiresFfl,
		ammoFflLocked,
		settings.isAmmoRegularMixed,
		settings.ammoRestrictedStates,
		settings.usStates,
		shippingState,
		shippingCountry,
		shippingDestination,
	] );

	useEffect( () => {
		const isFflRequired =
			( settings.hasFirearms && ! settings.isMixedCart ) ||
			( settings.isAmmoOnly && settings.isAmmoEnabled && ( ammoFflLocked || requiresFfl ) );
		fflStatusRef.current = {
			required: isFflRequired,
			selected: !! selectedDealer,
			isAmmoOnly: settings.isAmmoOnly,
		};
	}, [
		selectedDealer,
		settings.hasFirearms,
		settings.isMixedCart,
		settings.isAmmoOnly,
		settings.isAmmoEnabled,
		ammoFflLocked,
		requiresFfl,
	] );

	useEffect( () => {
		const checkoutStore = wp?.data?.select?.( 'wc/store/checkout' );
		if ( ! checkoutStore ) {
			return;
		}

		const FFL_NOTICE_ID = 'automaticffl-ffl-required';
		let wasBeforeProcessing = false;

		const unsubscribe = wp.data.subscribe( () => {
			const isBefore = !!(
				checkoutStore.isBeforeProcessing?.() ||
				checkoutStore.getCheckoutStatus?.() === 'before_processing'
			);

			if ( isBefore ) {
				wasBeforeProcessing = true;
				return;
			}

			if ( wasBeforeProcessing ) {
				wasBeforeProcessing = false;
				const { required, selected, isAmmoOnly } = fflStatusRef.current;

				if ( required && ! selected ) {
					const noticeStore = wp?.data?.dispatch?.( 'core/notices' );
					if ( noticeStore?.createNotice ) {
						const message = isAmmoOnly
							? ( settings.i18n?.selectDealerAmmoRequired || __( 'Please select an FFL dealer. Your state requires ammunition to be shipped to a licensed dealer.', 'automaticffl-for-wc' ) )
							: ( settings.i18n?.selectDealerBeforeOrder || __( 'Please select an FFL dealer before placing your order.', 'automaticffl-for-wc' ) );

						noticeStore.createNotice( 'error', message, {
							context: 'wc/checkout',
							id: FFL_NOTICE_ID,
						} );
					}
				}
			}
		} );

		return () => {
			unsubscribe();
			const noticeStore = wp?.data?.dispatch?.( 'core/notices' );
			noticeStore?.removeNotice?.( FFL_NOTICE_ID, 'wc/checkout' );
		};
	}, [] );

	useEffect( () => {
		if ( selectedDealer ) {
			const noticeStore = wp?.data?.dispatch?.( 'core/notices' );
			noticeStore?.removeNotice?.( 'automaticffl-ffl-required', 'wc/checkout' );
		}
	}, [ selectedDealer ] );

	// Clear the dealer when an ammo-only customer changes their destination
	// to an unrestricted state. Selecting a dealer also writes shippingState,
	// so the dealer's own state must keep the existing FFL workflow active.
	//
	// Runs even when ammoFflLocked is true: a user-driven switch to an
	// unrestricted state authoritatively resets the FFL flow. Without
	// this, the dealer's restricted-state address would silently remain
	// as the order's shipping (and the body class + hide-fields CSS
	// would stay on, leaving the customer's address form unusable —
	// State and ZIP styled as disabled, other shipping fields hidden
	// entirely).
	//
	// Restores the customer's pre-dealer address (with the now-current
	// state overriding the persisted one) so the form doesn't show the
	// dealer's street/city/zip pre-filled as "their" address. The
	// persisted snapshot was captured before the dealer pick in
	// handleDealerSelect; clearing it here lets a future dealer pick
	// recapture from the now-restored address.
	useEffect( () => {
		if ( ! settings.isAmmoOnly || ! settings.isAmmoEnabled ) {
			return;
		}
		if ( shippingCountry === '' && shippingState === '' ) {
			return;
		}
		if ( settings.ammoRestrictedStates.includes( shippingDestination ) ) {
			return;
		}
		const selectedDealerDestination = selectedDealerRef.current
			? ammoDestination.resolve(
				selectedDealerRef.current.countryCode || 'US',
				selectedDealerRef.current.stateOrProvinceCode || '',
				Object.keys( settings.usStates )
			)
			: '';
		if ( selectedDealerDestination && shippingDestination === selectedDealerDestination ) {
			return;
		}
		if ( ! selectedDealer && ! ammoFflLocked ) {
			return;
		}

		selectedDealerRef.current = null;
		setSelectedDealer( null );
		setAmmoFflLocked( false );
		setExtensionData( 'automaticffl', getDealerExtensionData() );

		if ( persistedCustomerAddress ) {
			setShippingAddress( {
				...persistedCustomerAddress,
				country: shippingCountry,
				state: shippingState,
			} );
		}
		persistedCustomerAddress = null;
	}, [
		shippingState,
		shippingCountry,
		shippingDestination,
		settings.isAmmoOnly,
		settings.isAmmoEnabled,
		settings.ammoRestrictedStates,
		settings.usStates,
		selectedDealer,
		ammoFflLocked,
		setExtensionData,
		setShippingAddress,
	] );

	if ( ! settings.isApiAvailable && ! noticeDismissed ) {
		return <ApiUnavailableNotice onDismiss={ () => setNoticeDismissed( true ) } />;
	}

	if ( ! settings.isApiAvailable && noticeDismissed ) {
		return null;
	}

	if ( ! settings.hasFirearms && ! settings.hasAmmo && ! settings.hasFflProducts ) {
		return null;
	}

	if ( editSettings.required && prefersCollection ) {
		return null;
	}

	if ( editSettings.required && ! accountAddressReady ) {
		return null;
	}

	if ( editSettings.required && destinationFresh && ! destinationReady ) {
		return null;
	}

	if ( settings.isFirearmsRegularMixed ) {
		return <MixedCartNotice message={ __( 'FFL items ship to your dealer. Regular items ship to you.', 'automaticffl-for-wc' ) } fflCount={ fflCount } regularCount={ regularCount } checkoutUrl={ settings.checkoutUrl } />;
	}

	if ( settings.isAmmoRegularMixed && settings.isAmmoEnabled ) {
		const isRestricted = shippingDestination && settings.ammoRestrictedStates.includes( shippingDestination );
		const stateName = settings.usStates[ shippingDestination ] || shippingDestination;
		return isRestricted ? <MixedCartNotice message={ `${ __( 'Ammunition and regular products in your cart require separate orders for shipping to', 'automaticffl-for-wc' ) } ${ stateName }.` } fflCount={ fflCount } regularCount={ regularCount } checkoutUrl={ settings.checkoutUrl } isAmmo /> : null;
	}

	if ( settings.isMixedCart && ! settings.isFirearmsRegularMixed && ! settings.isAmmoRegularMixed ) {
		return <MixedCartNotice message={ __( 'FFL products and regular products cannot be purchased together.', 'automaticffl-for-wc' ) } fflCount={ fflCount } regularCount={ regularCount } checkoutUrl={ settings.checkoutUrl } />;
	}

	if ( settings.isAmmoOnly && settings.isAmmoEnabled && ! ammoFflLocked ) {
		if ( ! shippingDestination ) {
			return (
				<div className="automaticffl-ammo-notice">
					<div className="wc-block-components-notices">
						<div className="wc-block-components-notice-banner is-info">
							<svg
								xmlns="http://www.w3.org/2000/svg"
								viewBox="0 0 24 24"
								width="24"
								height="24"
								aria-hidden="true"
								focusable="false"
							>
								<path d="M12 3.2c-4.8 0-8.8 3.9-8.8 8.8 0 4.8 3.9 8.8 8.8 8.8 4.8 0 8.8-3.9 8.8-8.8 0-4.8-4-8.8-8.8-8.8zm0 16c-4 0-7.2-3.2-7.2-7.2C4.8 8 8 4.8 12 4.8s7.2 3.2 7.2 7.2c0 4-3.2 7.2-7.2 7.2zM11 8h2v6h-2V8zm0 8h2v2h-2v-2z" />
							</svg>
							<div className="wc-block-components-notice-banner__content">
								{ settings.i18n?.ammoSelectState || __(
									'You have ammunition in your cart. Please select your shipping state to determine shipping options.',
									'automaticffl-for-wc'
								) }
							</div>
						</div>
					</div>
				</div>
			);
		}

		if ( ! requiresFfl ) {
			return null;
		}

		if ( ! settings.isConfigured ) {
			return (
				<div className="automaticffl-dealer-selection">
					<div className="wc-block-components-notices">
						<div className="wc-block-components-notice-banner is-error">
							<div className="wc-block-components-notice-banner__content">
								{ settings.i18n?.fflNotConfiguredContact || __(
									'FFL dealer selection is required for ammunition shipping to your state, but is not configured. Please contact the site administrator.',
									'automaticffl-for-wc'
								) }
							</div>
						</div>
					</div>
				</div>
			);
		}

		return (
			<div className="automaticffl-dealer-selection">
				<div className="wc-block-components-notices">
					<div className="wc-block-components-notice-banner is-info">
						<svg
							xmlns="http://www.w3.org/2000/svg"
							viewBox="0 0 24 24"
							width="24"
							height="24"
							aria-hidden="true"
							focusable="false"
						>
							<path d="M12 3.2c-4.8 0-8.8 3.9-8.8 8.8 0 4.8 3.9 8.8 8.8 8.8 4.8 0 8.8-3.9 8.8-8.8 0-4.8-4-8.8-8.8-8.8zm0 16c-4 0-7.2-3.2-7.2-7.2C4.8 8 8 4.8 12 4.8s7.2 3.2 7.2 7.2c0 4-3.2 7.2-7.2 7.2zM11 8h2v6h-2V8zm0 8h2v2h-2v-2z" />
						</svg>
						<div className="wc-block-components-notice-banner__content">
							{ settings.i18n?.selectDealerBelow || __(
								'FFL dealer selection is required for ammunition shipping to your state. Please select a dealer below.',
								'automaticffl-for-wc'
							) }
						</div>
					</div>
				</div>

				{ selectedDealer && (
					<SelectedDealerCard
						dealer={ selectedDealer }
						userName={ shippingName }
					/>
				) }

				<button
					type="button"
					className="wc-block-components-button wp-element-button ffl-search-button"
					onClick={ () => setIsModalOpen( true ) }
				>
					<svg
						xmlns="http://www.w3.org/2000/svg"
						viewBox="0 0 512 512"
						width="16"
						height="16"
						fill="currentColor"
						aria-hidden="true"
						style={ { verticalAlign: 'middle', marginRight: '8px' } }
					>
						<path d="M416 208c0 45.9-14.9 88.3-40 122.7L502.6 457.4c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L330.7 376c-34.4 25.2-76.8 40-122.7 40C93.1 416 0 322.9 0 208S93.1 0 208 0S416 93.1 416 208zM208 352a144 144 0 1 0 0-288 144 144 0 1 0 0 288z" />
					</svg>
					{ selectedDealer
						? __( 'Change Dealer', 'automaticffl-for-wc' )
						: __( 'Find a Dealer', 'automaticffl-for-wc' ) }
				</button>

				{ isModalOpen && (
					<DealerModal
						iframeUrl={ settings.iframeUrl }
						allowedOrigins={ settings.allowedOrigins }
						onSelect={ handleDealerSelect }
						onClose={ () => setIsModalOpen( false ) }
					/>
				) }
			</div>
		);
	}

	if ( ! settings.isConfigured ) {
		return (
			<div className="wc-block-components-notices">
				<div className="wc-block-components-notice-banner is-error">
					<div className="wc-block-components-notice-banner__content">
						{ __(
							'FFL dealer selection is not configured. Please contact the site administrator.',
							'automaticffl-for-wc'
						) }
					</div>
				</div>
			</div>
		);
	}

	const showInfoBanner = ! ( ammoFflLocked && selectedDealer );
	const infoBannerMessage = ammoFflLocked
		? __( 'Your state requires ammunition to be shipped to a licensed FFL dealer. Please select a dealer below.', 'automaticffl-for-wc' )
		: __( 'You have a firearm in your cart and must choose a Licensed Firearm Dealer (FFL) for the Shipping Address.', 'automaticffl-for-wc' );

	return (
		<div className="automaticffl-dealer-selection">
			{ showInfoBanner && (
				<div className="wc-block-components-notices">
					<div className="wc-block-components-notice-banner is-info">
						<svg
							xmlns="http://www.w3.org/2000/svg"
							viewBox="0 0 24 24"
							width="24"
							height="24"
							aria-hidden="true"
							focusable="false"
						>
							<path d="M12 3.2c-4.8 0-8.8 3.9-8.8 8.8 0 4.8 3.9 8.8 8.8 8.8 4.8 0 8.8-3.9 8.8-8.8 0-4.8-4-8.8-8.8-8.8zm0 16c-4 0-7.2-3.2-7.2-7.2C4.8 8 8 4.8 12 4.8s7.2 3.2 7.2 7.2c0 4-3.2 7.2-7.2 7.2zM11 8h2v6h-2V8zm0 8h2v2h-2v-2z" />
						</svg>
						<div className="wc-block-components-notice-banner__content">
							{ infoBannerMessage }
						</div>
					</div>
				</div>
			) }

			{ selectedDealer && (
				<SelectedDealerCard
					dealer={ selectedDealer }
					userName={ shippingName }
				/>
			) }

			<button
				type="button"
				className="wc-block-components-button wp-element-button ffl-search-button"
				onClick={ () => setIsModalOpen( true ) }
			>
				<svg
					xmlns="http://www.w3.org/2000/svg"
					viewBox="0 0 512 512"
					width="16"
					height="16"
					fill="currentColor"
					aria-hidden="true"
					style={ { verticalAlign: 'middle', marginRight: '8px' } }
				>
					<path d="M416 208c0 45.9-14.9 88.3-40 122.7L502.6 457.4c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L330.7 376c-34.4 25.2-76.8 40-122.7 40C93.1 416 0 322.9 0 208S93.1 0 208 0S416 93.1 416 208zM208 352a144 144 0 1 0 0-288 144 144 0 1 0 0 288z" />
				</svg>
				{ selectedDealer
					? __( 'Change Dealer', 'automaticffl-for-wc' )
					: __( 'Find a Dealer', 'automaticffl-for-wc' ) }
			</button>

			{ isModalOpen && (
				<DealerModal
					iframeUrl={ settings.iframeUrl }
					allowedOrigins={ settings.allowedOrigins }
					onSelect={ handleDealerSelect }
					onClose={ () => setIsModalOpen( false ) }
				/>
			) }
		</div>
	);
};

export default Block;
