/**
 * External dependencies
 */
import {
	ActionRow,
	FieldGroup,
	InlineStatus,
	Panel,
	PanelHeader,
} from '@extrachill/components';

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	getShippingAddress,
	updateReturnPolicy,
	updateShippingAddress,
} from '../api';

const RETURN_POLICY_MAX = 2000;

const US_STATES = [
	{ value: '', label: 'Select State' },
	{ value: 'AL', label: 'Alabama' },
	{ value: 'AK', label: 'Alaska' },
	{ value: 'AZ', label: 'Arizona' },
	{ value: 'AR', label: 'Arkansas' },
	{ value: 'CA', label: 'California' },
	{ value: 'CO', label: 'Colorado' },
	{ value: 'CT', label: 'Connecticut' },
	{ value: 'DE', label: 'Delaware' },
	{ value: 'FL', label: 'Florida' },
	{ value: 'GA', label: 'Georgia' },
	{ value: 'HI', label: 'Hawaii' },
	{ value: 'ID', label: 'Idaho' },
	{ value: 'IL', label: 'Illinois' },
	{ value: 'IN', label: 'Indiana' },
	{ value: 'IA', label: 'Iowa' },
	{ value: 'KS', label: 'Kansas' },
	{ value: 'KY', label: 'Kentucky' },
	{ value: 'LA', label: 'Louisiana' },
	{ value: 'ME', label: 'Maine' },
	{ value: 'MD', label: 'Maryland' },
	{ value: 'MA', label: 'Massachusetts' },
	{ value: 'MI', label: 'Michigan' },
	{ value: 'MN', label: 'Minnesota' },
	{ value: 'MS', label: 'Mississippi' },
	{ value: 'MO', label: 'Missouri' },
	{ value: 'MT', label: 'Montana' },
	{ value: 'NE', label: 'Nebraska' },
	{ value: 'NV', label: 'Nevada' },
	{ value: 'NH', label: 'New Hampshire' },
	{ value: 'NJ', label: 'New Jersey' },
	{ value: 'NM', label: 'New Mexico' },
	{ value: 'NY', label: 'New York' },
	{ value: 'NC', label: 'North Carolina' },
	{ value: 'ND', label: 'North Dakota' },
	{ value: 'OH', label: 'Ohio' },
	{ value: 'OK', label: 'Oklahoma' },
	{ value: 'OR', label: 'Oregon' },
	{ value: 'PA', label: 'Pennsylvania' },
	{ value: 'RI', label: 'Rhode Island' },
	{ value: 'SC', label: 'South Carolina' },
	{ value: 'SD', label: 'South Dakota' },
	{ value: 'TN', label: 'Tennessee' },
	{ value: 'TX', label: 'Texas' },
	{ value: 'UT', label: 'Utah' },
	{ value: 'VT', label: 'Vermont' },
	{ value: 'VA', label: 'Virginia' },
	{ value: 'WA', label: 'Washington' },
	{ value: 'WV', label: 'West Virginia' },
	{ value: 'WI', label: 'Wisconsin' },
	{ value: 'WY', label: 'Wyoming' },
	{ value: 'DC', label: 'District of Columbia' },
];

const ShippingTab = ( { seller } ) => {
	const [ loading, setLoading ] = useState( true );
	const [ saving, setSaving ] = useState( false );
	const [ success, setSuccess ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ address, setAddress ] = useState( {
		name: '',
		street1: '',
		street2: '',
		city: '',
		state: '',
		zip: '',
		country: 'US',
	} );
	const [ returnPolicy, setReturnPolicy ] = useState( '' );
	const [ policySaving, setPolicySaving ] = useState( false );
	const [ policySuccess, setPolicySuccess ] = useState( false );
	const [ policyError, setPolicyError ] = useState( '' );

	useEffect( () => {
		if ( ! seller ) {
			setLoading( false );
			return;
		}

		const load = async () => {
			setLoading( true );
			try {
				const data = await getShippingAddress( seller );
				if ( data?.address ) {
					setAddress( {
						name: data.address.name || '',
						street1: data.address.street1 || '',
						street2: data.address.street2 || '',
						city: data.address.city || '',
						state: data.address.state || '',
						zip: data.address.zip || '',
						country: 'US',
					} );
				}
				setReturnPolicy( data?.return_policy || '' );
			} catch {
				setError( 'Could not load shipping address.' );
			} finally {
				setLoading( false );
			}
		};

		load();
	}, [ seller ] );

	const handleSave = async () => {
		if ( ! address.name.trim() ) {
			setError( 'Name is required.' );
			return;
		}
		if ( ! address.street1.trim() ) {
			setError( 'Street address is required.' );
			return;
		}
		if ( ! address.city.trim() ) {
			setError( 'City is required.' );
			return;
		}
		if ( ! address.state ) {
			setError( 'State is required.' );
			return;
		}
		if ( ! address.zip.trim() ) {
			setError( 'ZIP code is required.' );
			return;
		}

		setSaving( true );
		setError( '' );
		setSuccess( false );

		try {
			await updateShippingAddress( seller, address );
			setSuccess( true );
			setTimeout( () => setSuccess( false ), 3000 );
		} catch ( err ) {
			setError( err?.message || 'Failed to save address.' );
		} finally {
			setSaving( false );
		}
	};

	const handleSavePolicy = async () => {
		setPolicySaving( true );
		setPolicyError( '' );
		setPolicySuccess( false );
		try {
			const result = await updateReturnPolicy( seller, returnPolicy );
			setReturnPolicy( result?.return_policy ?? returnPolicy );
			setPolicySuccess( true );
			setTimeout( () => setPolicySuccess( false ), 3000 );
		} catch ( err ) {
			setPolicyError( err?.message || 'Failed to save your policy.' );
		} finally {
			setPolicySaving( false );
		}
	};

	const updateField = ( field, value ) => {
		setAddress( ( prev ) => ( { ...prev, [ field ]: value } ) );
		setError( '' );
	};

	if ( loading ) {
		return (
			<Panel>
				<InlineStatus tone="info">
					Loading shipping address…
				</InlineStatus>
			</Panel>
		);
	}

	return (
		<Panel className="ec-asm__shipping">
			<PanelHeader description="Set up your shipping address for printing labels. This is where your orders will ship from." />

			{ error && <InlineStatus tone="error">{ error }</InlineStatus> }
			{ success && (
				<InlineStatus tone="success">
					Address saved successfully.
				</InlineStatus>
			) }

			<div className="ec-asm__form">
				<FieldGroup label="Name (for shipping label)" required>
					<input
						type="text"
						value={ address.name }
						onChange={ ( e ) =>
							updateField( 'name', e.target.value )
						}
						placeholder="Your name or business name"
					/>
				</FieldGroup>

				<FieldGroup label="Street Address" required>
					<input
						type="text"
						value={ address.street1 }
						onChange={ ( e ) =>
							updateField( 'street1', e.target.value )
						}
						placeholder="123 Main St"
					/>
				</FieldGroup>

				<FieldGroup label="Apartment, suite, etc.">
					<input
						type="text"
						value={ address.street2 }
						onChange={ ( e ) =>
							updateField( 'street2', e.target.value )
						}
						placeholder="Apt 4B"
					/>
				</FieldGroup>

				<div className="ec-asm__row">
					<FieldGroup label="City" required>
						<input
							type="text"
							value={ address.city }
							onChange={ ( e ) =>
								updateField( 'city', e.target.value )
							}
							placeholder="City"
						/>
					</FieldGroup>

					<FieldGroup label="State" required>
						<select
							value={ address.state }
							onChange={ ( e ) =>
								updateField( 'state', e.target.value )
							}
						>
							{ US_STATES.map( ( s ) => (
								<option key={ s.value } value={ s.value }>
									{ s.label }
								</option>
							) ) }
						</select>
					</FieldGroup>

					<FieldGroup label="ZIP Code" required>
						<input
							type="text"
							value={ address.zip }
							onChange={ ( e ) =>
								updateField( 'zip', e.target.value )
							}
							placeholder="12345"
							maxLength={ 10 }
						/>
					</FieldGroup>
				</div>

				<FieldGroup
					label="Country"
					help={
						<span className="ec-asm__muted">
							US domestic shipping only
						</span>
					}
				>
					<input
						type="text"
						value="United States"
						disabled
						className="ec-asm__field--disabled"
					/>
				</FieldGroup>

				<ActionRow className="ec-asm__actions">
					<button
						type="button"
						className="button-primary button-small"
						onClick={ handleSave }
						disabled={ saving }
					>
						{ saving ? 'Saving...' : 'Save Address' }
					</button>
				</ActionRow>
			</div>

			<div className="ec-asm__form">
				<h4>Shipping times and returns</h4>
				{ policyError && (
					<InlineStatus tone="error">{ policyError }</InlineStatus>
				) }
				{ policySuccess && (
					<InlineStatus tone="success">Policy saved.</InlineStatus>
				) }
				<FieldGroup
					label="Your shipping and return policy"
					help={
						<span className="ec-asm__muted">
							Shown on your storefront and on each of your product
							pages. Say how soon you ship and whether you accept
							returns or exchanges. { returnPolicy.length }/
							{ RETURN_POLICY_MAX }
						</span>
					}
				>
					<textarea
						rows={ 5 }
						maxLength={ RETURN_POLICY_MAX }
						value={ returnPolicy }
						onChange={ ( e ) => {
							setReturnPolicy( e.target.value );
							setPolicyError( '' );
						} }
						placeholder="Orders ship within 3 business days. Returns accepted within 30 days for unworn items; buyer pays return shipping."
					/>
				</FieldGroup>
				<ActionRow className="ec-asm__actions">
					<button
						type="button"
						className="button-secondary button-small"
						onClick={ handleSavePolicy }
						disabled={ policySaving }
					>
						{ policySaving ? 'Saving...' : 'Save Policy' }
					</button>
				</ActionRow>
			</div>
		</Panel>
	);
};

export default ShippingTab;
