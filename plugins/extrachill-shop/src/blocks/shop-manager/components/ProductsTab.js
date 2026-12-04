/**
 * ProductsTab - Product management with image uploads and size variants
 */

/**
 * External dependencies
 */
import {
	ActionRow,
	Badge,
	FieldGroup,
	InlineStatus,
	Panel,
	PanelHeader,
} from '@extrachill/components';

/**
 * WordPress dependencies
 */
import {
	useState,
	useEffect,
	useMemo,
	useCallback,
	useRef,
	useId,
} from '@wordpress/element';

/**
 * Internal dependencies
 */
import DraggableList from './DraggableList';
import {
	createShopProduct,
	deleteShopProduct,
	deleteShopProductImage,
	updateShopProduct,
	uploadShopProductImages,
} from '../api';

const STANDARD_SIZES = [ 'XS', 'S', 'M', 'L', 'XL', 'XXL' ];

const STATUS_LABELS = {
	publish: 'Published',
	pending: 'Pending review',
	draft: 'Draft',
};

const PENDING_NOTICE =
	'Thanks! Your product is pending review and will appear in the shop once it is approved.';

const emptyDraft = () => ( {
	status: 'draft',
	name: '',
	price: '',
	sale_price: '',
	showReducedPrice: false,
	stock_quantity: '',
	description: '',
	has_sizes: false,
	sizes: STANDARD_SIZES.map( ( name ) => ( { name, stock: 0 } ) ),
	ships_free: false,
	in_person: false,
	presale: false,
	presale_cap: '',
	presale_ships_by: '',
	presale_acknowledgment: '',
} );

const ProductsTab = ( {
	seller,
	products,
	loading,
	error,
	stripeStatus,
	canConfigurePresale,
	fees,
	onOpenPayments,
	onRefresh,
} ) => {
	const [ draft, setDraft ] = useState( emptyDraft() );
	const [ editingId, setEditingId ] = useState( 0 );
	const [ initialHasSizes, setInitialHasSizes ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ localError, setLocalError ] = useState( '' );
	const [ savedNotice, setSavedNotice ] = useState( '' );
	const [ showForm, setShowForm ] = useState( false );
	const panelRef = useRef( null );
	const priceId = useId();
	const reducedPriceId = useId();
	const [ imagesDraft, setImagesDraft ] = useState( [] );
	const [ pendingImageFiles, setPendingImageFiles ] = useState( [] );
	const [ previewUrls, setPreviewUrls ] = useState( {} );

	useEffect( () => {
		setDraft( emptyDraft() );
		setEditingId( 0 );
		setInitialHasSizes( false );
		setLocalError( '' );
		setSavedNotice( '' );
		setShowForm( false );
		setImagesDraft( [] );
		setPendingImageFiles( [] );
		setPreviewUrls( {} );
	}, [ seller ] );

	useEffect( () => {
		if ( localError && panelRef.current ) {
			panelRef.current.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
		}
	}, [ localError ] );

	// Products are already scoped to the selected seller by the API.
	const sellerProducts = useMemo(
		() => ( Array.isArray( products ) ? products : [] ),
		[ products ]
	);

	const merchTable = sellerProducts.find(
		( product ) => product.merch_table_url
	);
	const initialPresale = !! sellerProducts.find(
		( product ) => product.id === editingId
	)?.presale;
	const canReceivePayments = !! stripeStatus?.can_receive_payments;

	const getProductStatusTone = ( status ) => {
		if ( status === 'publish' ) {
			return 'success';
		}
		return status === 'pending' ? 'warning' : 'muted';
	};

	const startEdit = ( product ) => {
		setSavedNotice( '' );
		setEditingId( product.id );
		setInitialHasSizes(
			Array.isArray( product.sizes ) && product.sizes.length > 0
		);
		setShowForm( true );
		setImagesDraft( Array.isArray( product.images ) ? product.images : [] );
		setPendingImageFiles( [] );
		setPreviewUrls( {} );

		const hasSizes =
			Array.isArray( product.sizes ) && product.sizes.length > 0;
		const sizes = hasSizes
			? STANDARD_SIZES.map( ( name ) => {
					const existing = product.sizes.find(
						( s ) => s.name === name
					);
					return { name, stock: existing ? existing.stock : 0 };
				} )
			: STANDARD_SIZES.map( ( name ) => ( { name, stock: 0 } ) );

		const stockValue = product.manage_stock
			? String( product.stock_quantity || 0 )
			: '';

		setDraft( {
			status: product.status || 'draft',
			name: product.name || '',
			price: product.price || '',
			sale_price: product.sale_price || '',
			showReducedPrice: !! product.sale_price,
			stock_quantity: stockValue,
			description: product.description || '',
			has_sizes: hasSizes,
			sizes,
			ships_free: product.ships_free || false,
			in_person: product.in_person || false,
			presale: !! product.presale,
			presale_cap: product.presale_cap || '',
			presale_ships_by: product.presale_ships_by || '',
			presale_acknowledgment: product.presale_acknowledgment || '',
		} );
	};

	const reset = () => {
		setEditingId( 0 );
		setInitialHasSizes( false );
		setDraft( emptyDraft() );
		setImagesDraft( [] );
		setPendingImageFiles( [] );
		setPreviewUrls( {} );
		setLocalError( '' );
		setShowForm( false );
	};

	const cleanupPreviews = useCallback( () => {
		setPreviewUrls( ( prev ) => {
			if ( window?.URL?.revokeObjectURL ) {
				Object.values( prev ).forEach( ( url ) => {
					window.URL.revokeObjectURL( url );
				} );
			}
			return {};
		} );
	}, [] );

	const save = async () => {
		if ( ! seller ) {
			setLocalError( 'Select a shop first.' );
			return;
		}

		if ( ! draft.name.trim() ) {
			setLocalError( 'Product name is required.' );
			return;
		}

		const priceNumber = parseFloat( draft.price );
		if ( ! Number.isFinite( priceNumber ) || priceNumber <= 0 ) {
			setLocalError( 'Price must be greater than zero.' );
			return;
		}

		const cap = Number( draft.presale_cap );
		if (
			canConfigurePresale &&
			draft.presale &&
			( ! Number.isSafeInteger( cap ) ||
				cap < 1 ||
				! draft.presale_ships_by )
		) {
			setLocalError(
				'Enter a positive presale cap and a ships-by date.'
			);
			return;
		}

		const wantsPublish = draft.status === 'publish';
		if ( wantsPublish && ! canReceivePayments ) {
			setLocalError(
				'Connect payouts in the Payments tab before products can go live.'
			);
			return;
		}

		if ( wantsPublish ) {
			const existingCount = imagesDraft.length;
			const pendingCount = pendingImageFiles.length;
			if ( ! editingId && pendingCount === 0 ) {
				setLocalError( 'Add at least one image before publishing.' );
				return;
			}
			if ( editingId && existingCount === 0 && pendingCount === 0 ) {
				setLocalError( 'Add at least one image before publishing.' );
				return;
			}
		}

		setSaving( true );
		setLocalError( '' );
		setSavedNotice( '' );
		try {
			const hasStockValue =
				draft.stock_quantity !== '' && draft.stock_quantity !== null;
			const payload = {
				name: draft.name,
				price: priceNumber,
				sale_price: draft.sale_price
					? parseFloat( draft.sale_price )
					: 0,
				manage_stock: draft.has_sizes || hasStockValue,
				stock_quantity: hasStockValue
					? parseInt( draft.stock_quantity, 10 ) || 0
					: 0,
				description: draft.description,
				ships_free: draft.ships_free,
				in_person: draft.in_person,
			};

			if ( canConfigurePresale && ( initialPresale || draft.presale ) ) {
				payload.presale = draft.presale;
				if ( draft.presale ) {
					payload.presale_cap = cap;
					payload.presale_ships_by = draft.presale_ships_by;
					payload.presale_acknowledgment =
						draft.presale_acknowledgment;
				}
			}

			// A product pending review keeps its status until an admin acts.
			if ( draft.status !== 'pending' ) {
				payload.status = draft.status;
			}

			let savedStatus = '';
			if ( draft.has_sizes ) {
				payload.sizes = draft.sizes.map( ( s ) => ( {
					name: s.name,
					stock: Math.max( 0, parseInt( s.stock, 10 ) || 0 ),
				} ) );
			} else if ( editingId && initialHasSizes ) {
				payload.sizes = [];
			}

			if ( editingId ) {
				const updated = await updateShopProduct( editingId, payload );
				savedStatus = updated?.status || '';
				if ( pendingImageFiles.length > 0 ) {
					await uploadShopProductImages(
						editingId,
						pendingImageFiles
					);
				}
			} else {
				const createPayload = wantsPublish
					? { ...payload, status: 'draft' }
					: payload;
				const created = await createShopProduct(
					seller,
					createPayload
				);
				const createdId = created?.id;
				if ( createdId && pendingImageFiles.length > 0 ) {
					await uploadShopProductImages(
						createdId,
						pendingImageFiles
					);
				}
				savedStatus = created?.status || '';
				if ( createdId && wantsPublish ) {
					const published = await updateShopProduct( createdId, {
						status: 'publish',
					} );
					savedStatus = published?.status || '';
				}
			}

			cleanupPreviews();
			await onRefresh();
			reset();
			// The server decides: sellers who request publish may land in review.
			if ( savedStatus === 'pending' ) {
				setSavedNotice( PENDING_NOTICE );
			}
		} catch ( err ) {
			setLocalError( err?.message || 'Save failed.' );
		} finally {
			setSaving( false );
		}
	};

	const trash = async ( productId ) => {
		setSaving( true );
		setLocalError( '' );
		try {
			await deleteShopProduct( productId );
			await onRefresh();
			if ( editingId === productId ) {
				reset();
			}
		} catch ( err ) {
			setLocalError( err?.message || 'Delete failed.' );
		} finally {
			setSaving( false );
		}
	};

	const reorderImages = useCallback(
		async ( newItems ) => {
			if ( ! editingId ) {
				setImagesDraft( newItems );
				return;
			}

			setImagesDraft( newItems );
			setSaving( true );
			setLocalError( '' );
			try {
				await updateShopProduct( editingId, {
					image_ids: newItems.map( ( img ) => img.id ),
				} );
				await onRefresh();
			} catch ( err ) {
				setLocalError( err?.message || 'Reorder failed.' );
			} finally {
				setSaving( false );
			}
		},
		[ editingId, onRefresh ]
	);

	const onPickImagesForDraft = ( e ) => {
		const files = Array.from( e.target.files || [] );
		e.target.value = '';

		if ( files.length === 0 ) {
			return;
		}

		setLocalError( '' );
		setPendingImageFiles( ( prev ) => {
			const available = 5 - imagesDraft.length - prev.length;
			if ( available <= 0 ) {
				setLocalError(
					'you already have five images. please delete one before uploading another'
				);
				return prev;
			}

			const toAdd = files.slice( 0, available );
			setPreviewUrls( ( current ) => {
				const next = { ...current };
				if ( window?.URL?.createObjectURL ) {
					toAdd.forEach( ( file ) => {
						next[ file.name + file.size + file.lastModified ] =
							window.URL.createObjectURL( file );
					} );
				}
				return next;
			} );
			return [ ...prev, ...toAdd ];
		} );
	};

	const deleteImage = useCallback(
		async ( attachmentId ) => {
			if ( ! editingId ) {
				setLocalError(
					'Save the product first before deleting images.'
				);
				return;
			}

			setSaving( true );
			setLocalError( '' );
			try {
				await deleteShopProductImage( editingId, attachmentId );
				await onRefresh();
			} catch ( err ) {
				setLocalError( err?.message || 'Delete failed.' );
			} finally {
				setSaving( false );
			}
		},
		[ editingId, onRefresh ]
	);

	const uploadPendingImages = useCallback( async () => {
		if ( ! editingId ) {
			setLocalError( 'Save the product first before uploading images.' );
			return;
		}

		if ( pendingImageFiles.length === 0 ) {
			return;
		}

		setSaving( true );
		setLocalError( '' );
		try {
			await uploadShopProductImages( editingId, pendingImageFiles );
			cleanupPreviews();
			setPendingImageFiles( [] );
			await onRefresh();
		} catch ( err ) {
			setLocalError( err?.message || 'Upload failed.' );
		} finally {
			setSaving( false );
		}
	}, [ editingId, pendingImageFiles, onRefresh, cleanupPreviews ] );

	let saveLabel = editingId ? 'Save Changes' : 'Create Product';
	if ( saving ) {
		saveLabel = 'Saving';
	}

	const startNew = () => {
		cleanupPreviews();
		setSavedNotice( '' );
		setShowForm( true );
		setEditingId( 0 );
		setDraft( emptyDraft() );
		setImagesDraft( [] );
		setPendingImageFiles( [] );
		setLocalError( '' );
	};

	const stripeNote = useMemo( () => {
		if ( ! seller || canReceivePayments ) {
			return '';
		}

		if ( ! stripeStatus?.connected ) {
			return 'Connect payouts in the Payments tab before products can go live.';
		}

		if ( stripeStatus?.status === 'pending' ) {
			return 'Payout setup has started. Finish setup in the Payments tab before publishing products.';
		}

		if ( stripeStatus?.status === 'restricted' ) {
			return 'Your payout account needs more information. Visit the Payments tab to finish setup before publishing.';
		}

		return 'Set up payouts in the Payments tab before products can go live.';
	}, [ seller, canReceivePayments, stripeStatus ] );

	return (
		<div ref={ panelRef }>
			<Panel className="ec-asm__products-panel">
				<PanelHeader
					actions={
						seller &&
						! loading &&
						! showForm &&
						sellerProducts.length > 0 ? (
							<button
								type="button"
								className="button-primary button-small"
								onClick={ startNew }
							>
								Add Product
							</button>
						) : null
					}
				/>
				{ loading && (
					<InlineStatus tone="info">Loading products…</InlineStatus>
				) }
				{ error && <InlineStatus tone="error">{ error }</InlineStatus> }
				{ localError && (
					<InlineStatus tone="error">{ localError }</InlineStatus>
				) }
				{ savedNotice && (
					<div className="notice notice-info" role="status">
						<p>{ savedNotice }</p>
					</div>
				) }
				{ stripeNote && (
					<div>
						<InlineStatus tone="warning">
							<strong>Note:</strong> { stripeNote }
						</InlineStatus>
						{ typeof onOpenPayments === 'function' && (
							<button
								type="button"
								className="button-secondary button-small"
								onClick={ onOpenPayments }
							>
								Go to Payments
							</button>
						) }
					</div>
				) }

				{ ! loading && merchTable && (
					<p className="ec-asm__muted">
						<strong>Merch table:</strong>{ ' ' }
						<a
							href={ merchTable.merch_table_url }
							target="_blank"
							rel="noreferrer"
						>
							Open pay-me page
						</a>
						{ merchTable.merch_table_qr_url && (
							<>
								{ ' · ' }
								<a
									href={ merchTable.merch_table_qr_url }
									target="_blank"
									rel="noreferrer"
								>
									QR code
								</a>
							</>
						) }
					</p>
				) }

				<div className="ec-asm__products">
					{ sellerProducts.map( ( product ) => (
						<div key={ product.id } className="ec-asm__product">
							<img
								className="ec-asm__product-image"
								src={ product.image?.url || '' }
								alt=""
							/>
							<div className="ec-asm__meta">
								<div className="ec-asm__name">
									{ product.name }
								</div>
								<div className="ec-asm__muted">
									<span>
										${ product.sale_price || product.price }
									</span>
									<Badge
										tone={ getProductStatusTone(
											product.status
										) }
										variant="solid"
									>
										{ STATUS_LABELS[ product.status ] ||
											product.status }
									</Badge>
								</div>
								{ product.presale && (
									<p>
										Presale · Ships by{ ' ' }
										{ product.presale_ships_by } ·{ ' ' }
										{ product.stock_quantity } remaining
									</p>
								) }
								{ ! product.presale &&
									Array.isArray( product.sizes ) &&
									product.sizes.length > 0 && (
										<div className="ec-asm__product-sizes">
											{ product.sizes.map( ( size ) => (
												<span
													key={ size.name }
													className={ `ec-asm__product-size${ size.stock > 0 ? '' : ' is-out' }` }
												>
													{ size.name }
												</span>
											) ) }
										</div>
									) }
								{ product.in_person &&
									product.status === 'publish' &&
									product.in_person_checkout_url && (
										<div className="ec-asm__muted ec-asm__pay-links">
											<a
												href={
													product.in_person_checkout_url
												}
												target="_blank"
												rel="noreferrer"
											>
												Pay-me link
											</a>
											{ product.in_person_qr_url && (
												<>
													{ ' · ' }
													<a
														href={
															product.in_person_qr_url
														}
														target="_blank"
														rel="noreferrer"
													>
														QR code
													</a>
												</>
											) }
										</div>
									) }
							</div>
							<div className="ec-asm__actions">
								<button
									type="button"
									className="ec-asm__icon-btn"
									onClick={ () => startEdit( product ) }
									disabled={ saving }
								>
									<span className="dashicons dashicons-edit"></span>
								</button>
								<button
									type="button"
									className="ec-asm__icon-btn ec-asm__icon-btn--danger"
									onClick={ () => trash( product.id ) }
									disabled={ saving }
								>
									<span className="dashicons dashicons-trash"></span>
								</button>
							</div>
						</div>
					) ) }
				</div>

				{ ! loading && sellerProducts.length === 0 && ! showForm && (
					<Panel compact>
						<p>No products yet.</p>
						<button
							type="button"
							className="button-primary button-small"
							onClick={ startNew }
						>
							Create your first product
						</button>
					</Panel>
				) }

				{ showForm && (
					<Panel>
						<PanelHeader
							actions={
								<select
									className="ec-asm__status-select"
									value={ draft.status }
									aria-label="Product visibility"
									onChange={ ( e ) => {
										const next = e.target.value;
										if (
											next === 'publish' &&
											! canReceivePayments
										) {
											setLocalError(
												'Connect payouts in the Payments tab before products can go live.'
											);
											return;
										}
										setLocalError( '' );
										setDraft( ( prev ) => ( {
											...prev,
											status: next,
										} ) );
									} }
									disabled={ saving }
								>
									<option value="draft">Draft</option>
									{ draft.status === 'pending' && (
										<option value="pending">
											Pending review
										</option>
									) }
									<option value="publish">Published</option>
								</select>
							}
						/>
						<div className="ec-asm__form">
							<FieldGroup label="Name" required>
								<input
									type="text"
									value={ draft.name }
									onChange={ ( e ) =>
										setDraft( ( prev ) => ( {
											...prev,
											name: e.target.value,
										} ) )
									}
								/>
							</FieldGroup>

							<div className="ec-asm__image">
								<PanelHeader description="Up to 5 images. First image is featured. Drag to reorder." />

								<ActionRow className="ec-asm__actions">
									<label
										className="button-secondary button-small"
										htmlFor="ec-asm-image-input"
									>
										<input
											id="ec-asm-image-input"
											className="ec-asm__file-input"
											type="file"
											accept="image/*"
											multiple
											onChange={ onPickImagesForDraft }
											disabled={ saving }
										/>
										{ editingId
											? 'Choose Images'
											: 'Choose Images' }
									</label>
									{ editingId &&
									pendingImageFiles.length > 0 ? (
										<button
											type="button"
											className="button-secondary button-small"
											onClick={ uploadPendingImages }
											disabled={ saving }
										>
											Upload { pendingImageFiles.length }
										</button>
									) : null }
									{ pendingImageFiles.length > 0 ? (
										<button
											type="button"
											className="button-secondary button-small"
											onClick={ () => {
												cleanupPreviews();
												setPendingImageFiles( [] );
											} }
											disabled={ saving }
										>
											Clear selection
										</button>
									) : null }
								</ActionRow>

								{ ( imagesDraft.length > 0 ||
									pendingImageFiles.length > 0 ) && (
									<div className="ec-asm__images">
										{ imagesDraft.length > 0 && (
											<DraggableList
												items={ imagesDraft }
												onReorder={ reorderImages }
												renderItem={ ( img, index ) => (
													<div className="ec-asm__image-item">
														<img
															className="ec-asm__image-preview"
															src={ img.url }
															alt=""
														/>
														<div className="ec-asm__image-meta">
															{ index === 0 ? (
																<Badge
																	tone="success"
																	variant="solid"
																>
																	Featured
																</Badge>
															) : (
																<Badge tone="muted">
																	Gallery
																</Badge>
															) }
														</div>
														<button
															type="button"
															className="ec-asm__icon-btn ec-asm__icon-btn--danger"
															onClick={ () =>
																deleteImage(
																	img.id
																)
															}
															disabled={ saving }
														>
															<span className="dashicons dashicons-trash"></span>
														</button>
													</div>
												) }
											/>
										) }

										{ pendingImageFiles.length > 0 && (
											<div className="ec-asm__pending">
												<div className="ec-asm__pending-title">
													Selected (not uploaded yet)
												</div>
												<div className="ec-asm__pending-grid">
													{ pendingImageFiles.map(
														( file ) => {
															const key =
																file.name +
																file.size +
																file.lastModified;
															const url =
																previewUrls[
																	key
																];
															return (
																<div
																	key={ key }
																	className="ec-asm__pending-item"
																>
																	{ url ? (
																		<img
																			className="ec-asm__image-preview"
																			src={
																				url
																			}
																			alt=""
																		/>
																	) : null }
																	<div className="ec-asm__muted">
																		{
																			file.name
																		}
																	</div>
																</div>
															);
														}
													) }
												</div>
											</div>
										) }
									</div>
								) }
							</div>

							<div className="ec-asm__pricing">
								<FieldGroup
									label="Price"
									htmlFor={ priceId }
									required
									help={
										fees?.merch_summary ? (
											<span className="ec-asm__muted">
												{ fees.merch_summary }
											</span>
										) : undefined
									}
								>
									<input
										type="number"
										step="0.01"
										id={ priceId }
										value={ draft.price }
										onChange={ ( e ) =>
											setDraft( ( prev ) => ( {
												...prev,
												price: e.target.value,
											} ) )
										}
									/>
								</FieldGroup>
								{ draft.showReducedPrice && (
									<FieldGroup
										label="Reduced price"
										htmlFor={ reducedPriceId }
										help={
											<span id={ `${ reducedPriceId }-help` }>
												Buyers see the regular price crossed out.
											</span>
										}
									>
										<input
											id={ reducedPriceId }
											aria-describedby={ `${ reducedPriceId }-help` }
											type="number"
											step="0.01"
											value={ draft.sale_price }
											onChange={ ( e ) =>
												setDraft( ( prev ) => ( {
													...prev,
													sale_price: e.target.value,
												} ) )
											}
										/>
									</FieldGroup>
								) }
								<button
									type="button"
									className="button-small"
									aria-expanded={ draft.showReducedPrice }
									aria-controls={ draft.showReducedPrice ? reducedPriceId : undefined }
									disabled={ saving }
									onClick={ () =>
										setDraft( ( prev ) => ( {
											...prev,
											showReducedPrice: ! prev.showReducedPrice,
											sale_price: '',
										} ) )
									}
								>
									{ draft.showReducedPrice
										? 'Remove reduced price'
										: 'Reduce price' }
								</button>
							</div>

							<FieldGroup label="Description">
								<textarea
									rows={ 4 }
									value={ draft.description }
									onChange={ ( e ) =>
										setDraft( ( prev ) => ( {
											...prev,
											description: e.target.value,
										} ) )
									}
								/>
							</FieldGroup>

							<div className="ec-asm__stock-section">
								<h4>Stock</h4>

								{ canConfigurePresale && (
									<label
										className="ec-asm__sizes-toggle"
										htmlFor="ec-asm-presale"
									>
										<input
											id="ec-asm-presale"
											type="checkbox"
											checked={ draft.presale }
											onChange={ ( e ) =>
												setDraft( {
													...draft,
													presale: e.target.checked,
												} )
											}
										/>
										Presale
									</label>
								) }
								{ canConfigurePresale && draft.presale && (
									<>
										<FieldGroup
											label="Presale cap"
											help="Total units shared across all sizes. The cap is fixed once saved."
										>
											<input
												type="number"
												min="1"
												required
												readOnly={ initialPresale }
												value={ draft.presale_cap }
												onChange={ ( e ) =>
													setDraft( {
														...draft,
														presale_cap:
															e.target.value,
													} )
												}
											/>
										</FieldGroup>
										<FieldGroup label="Ships by">
											<input
												type="date"
												required
												value={ draft.presale_ships_by }
												onChange={ ( e ) =>
													setDraft( {
														...draft,
														presale_ships_by:
															e.target.value,
													} )
												}
											/>
										</FieldGroup>
										<FieldGroup
											label="Acknowledgment text (optional)"
											help="Use {cap} and {date} to insert the cap and ships-by date."
										>
											<textarea
												value={
													draft.presale_acknowledgment
												}
												onChange={ ( e ) =>
													setDraft( {
														...draft,
														presale_acknowledgment:
															e.target.value,
													} )
												}
												placeholder="I understand this is a limited presale run of {cap}. It ships by {date}, and I'll be emailed when my order ships."
											/>
										</FieldGroup>
									</>
								) }

								{ ! draft.presale && ! draft.has_sizes && (
									<FieldGroup label="Stock Quantity">
										<input
											type="number"
											min="0"
											value={ draft.stock_quantity }
											onChange={ ( e ) =>
												setDraft( ( prev ) => ( {
													...prev,
													stock_quantity:
														e.target.value,
												} ) )
											}
											placeholder="Unlimited"
										/>
									</FieldGroup>
								) }

								<label
									className="ec-asm__sizes-toggle"
									htmlFor="ec-asm-has-sizes"
								>
									<input
										id="ec-asm-has-sizes"
										type="checkbox"
										checked={ !! draft.has_sizes }
										onChange={ ( e ) => {
											const nextHasSizes =
												e.target.checked;
											if ( nextHasSizes ) {
												setDraft( ( prev ) => ( {
													...prev,
													has_sizes: true,
													stock_quantity: '',
												} ) );
												return;
											}
											const total = draft.sizes.reduce(
												( sum, s ) => {
													const val = parseInt(
														s.stock,
														10
													);
													return (
														sum +
														( Number.isFinite( val )
															? val
															: 0 )
													);
												},
												0
											);
											setDraft( ( prev ) => ( {
												...prev,
												has_sizes: false,
												stock_quantity: String( total ),
											} ) );
										} }
									/>
									This product has sizes
								</label>

								{ draft.has_sizes && draft.presale && (
									<p>
										{ draft.sizes
											.map( ( size ) => size.name )
											.join( ', ' ) }{ ' ' }
										share the presale cap.
									</p>
								) }
								{ draft.has_sizes && ! draft.presale && (
									<>
										<div className="ec-asm__size-grid">
											{ draft.sizes.map(
												( size, index ) => (
													<div
														key={ size.name }
														className="ec-asm__size-row"
													>
														<span className="ec-asm__size-name">
															{ size.name }
														</span>
														<input
															type="number"
															min="0"
															value={ size.stock }
															onChange={ (
																e
															) => {
																const newSizes =
																	[
																		...draft.sizes,
																	];
																newSizes[
																	index
																] = {
																	...size,
																	stock: e
																		.target
																		.value,
																};
																setDraft(
																	(
																		prev
																	) => ( {
																		...prev,
																		sizes: newSizes,
																	} )
																);
															} }
															placeholder="0"
														/>
													</div>
												)
											) }
										</div>
										<div className="ec-asm__stock-total">
											Total:{ ' ' }
											{ draft.sizes.reduce(
												( sum, s ) => {
													const val = parseInt(
														s.stock,
														10
													);
													return (
														sum +
														( Number.isFinite( val )
															? val
															: 0 )
													);
												},
												0
											) }
										</div>
									</>
								) }
							</div>

							<div className="ec-asm__shipping-section">
								<h4>Shipping</h4>
								<label
									className="ec-asm__ships-free-toggle"
									htmlFor="ec-asm-ships-free"
								>
									<input
										id="ec-asm-ships-free"
										type="checkbox"
										checked={ !! draft.ships_free }
										onChange={ ( e ) =>
											setDraft( ( prev ) => ( {
												...prev,
												ships_free: e.target.checked,
											} ) )
										}
									/>
									Ships free
								</label>
								<p className="ec-asm__muted">
									For small items you&apos;ll ship yourself
									without a label (stickers, patches, etc.)
								</p>
								<label
									className="ec-asm__ships-free-toggle"
									htmlFor="ec-asm-in-person"
								>
									<input
										id="ec-asm-in-person"
										type="checkbox"
										checked={ !! draft.in_person }
										onChange={ ( e ) =>
											setDraft( ( prev ) => ( {
												...prev,
												in_person: e.target.checked,
											} ) )
										}
									/>
									Sell in person
								</label>
								<p className="ec-asm__muted">
									Get a pay-me link and QR code to show at
									gigs. Buyers pay on their phone, pay no
									shipping, and you hand the item over.
								</p>
							</div>

							<ActionRow className="ec-asm__actions">
								<button
									type="button"
									className="button-primary button-small"
									onClick={ save }
									disabled={ saving }
								>
									{ saveLabel }
								</button>
								{ editingId ? (
									<button
										type="button"
										className="button-secondary button-small"
										onClick={ reset }
										disabled={ saving }
									>
										Cancel
									</button>
								) : null }
							</ActionRow>
						</div>
					</Panel>
				) }
			</Panel>
		</div>
	);
};

export default ProductsTab;
