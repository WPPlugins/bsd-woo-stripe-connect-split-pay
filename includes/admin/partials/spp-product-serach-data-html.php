<?php

/**
 * @file
 * Search data html builder file.
 * @package     bspscw
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Sorry!' );
}
global $post, $bsd_sca;
$get_accounts = $bsd_sca->get_stored_accounts();

$level        = 'bulk_editor';
$get_accounts = apply_filters( 'spp_get_stored_accounts', $get_accounts, $level );

$page      = 1;
$html      = $search = '';
$tax_query    = $categories = $pro_query = $products_id = $product_attribute_query = $pv_query = $get_tax_products_id = array();
$only_matched_child_ids = array();
$pages     = array();
$all_variations = false;
$and_condition_group = array();

if(isset($_POST["all_variations"]) && $_POST["all_variations"] == "true"){
	$all_variations = true;
}
if ( isset( $_POST['filter_type'] ) && ! empty( $_POST['filter_type'] ) ) {
	$filter_contain = $_POST['filter_contain'];
	$filter_value   = $_POST['filter_value'];

	foreach ( $_POST['filter_type'] as $key => $value ) {
		if ( $value == 'categories' && isset( $filter_contain[ $key ] ) && isset( $filter_value[ $key ] ) ) { // categories
			$categories[ $key ]['condition'] = str_replace(array( 'is_any_of', 'is_none_of' ), array(
				'IN',
				'NOT IN',
			), $filter_contain[ $key ]);
			$categories[ $key ]['value']     = $filter_value[ $key ];
		} elseif ( $value == 'post_title' ) { // product
			$pro_query[ $key ]['title']['condition'] = $filter_contain[ $key ];
			$pro_query[ $key ]['title']['value']     = $filter_value[ $key ];
		} elseif ( $value == 'pa' ) {
			$attribute_query = array();
			$product_attributes = wc_get_attribute_taxonomies();
			if ( ! empty( $product_attributes ) ) {
				$attribute_query[ $key ]['pa']['condition'] = $filter_contain[ $key ];
				$attribute_query[ $key ]['pa']['value']     = $filter_value[ $key ];
				if ( empty( $products_id ) ) {
					$products_id = $this->get_product_from_attribute_search( $attribute_query, $all_variations );
					$only_matched_child_ids = $products_id;
					if($all_variations == false){
						if(isset($products_id[0])){
							$products_id = array_merge($products_id[0], array_keys($products_id));
						}else{
							$products_id = array_keys($products_id);	
						}
				}
				} else {
					$iterate_products_id = $this->get_product_from_attribute_search( $attribute_query, $all_variations );

					$only_matched_child_ids = $iterate_products_id;
					if($all_variations == false){
						if(isset($iterate_products_id[0])){
							$products_id = array_merge($iterate_products_id[0], array_keys($iterate_products_id));
				} else {
							$products_id = array_keys($iterate_products_id);
						}
					}
					$products_id         = array_merge( $products_id, $iterate_products_id );
					
				}
			}
		} else { // sku
			$pro_query[ $key ]['sku']['condition'] = $filter_contain[ $key ];
			$pro_query[ $key ]['sku']['value']     = $filter_value[ $key ];
		}
	}
}


if ( ! empty( $categories ) ) {
	$and_condition_group[] = 'categories';
	foreach ( $categories as $key => $cat ) {
		/*
		$tax_query[ $key ]['relation'] = 'AND';
		$tax_query[ $key ][]           = array(
			'taxonomy' => 'product_cat',
			'field'    => 'term_taxonomy_id ',
			'terms'    => $cat['value'],
			'operator' => $cat['condition'],
		); */

		$temp_get_tax_products_id = $this->get_taxonomy_product_ids( $cat );
		
		$get_tax_products_id = array_merge( $get_tax_products_id, $temp_get_tax_products_id );
	}
}

if ( isset( $_POST['paged'] ) && ! empty( $_POST['paged'] ) ) {
	$page = $_POST['paged'];
}


$product_args = array(
	'post_type'      => array( 'product', 'product_variation' ),
	'post_status'    => 'publish',
	'posts_per_page' => 100,
	'paged'          => $page,
	'order'          => 'DESC',
	'orderby'        => 'ID',
);


if ( ! empty( $pro_query ) ) {
	
	if ( empty( $products_id ) ) {
		
		$products_id = $this->get_product_title_sku_result( $pro_query, $get_tax_products_id, $all_variations );
		$and_condition_group[]  = 'title_sku';
		$only_matched_child_ids = $products_id;
		if($all_variations == false){
			if(isset($products_id[0])){
				$products_id = array_merge($products_id[0], array_keys($products_id));
	} else {
				$products_id = array_keys($products_id);	
			}
		}
	} else {
		$iterate_products_id = $this->get_product_title_sku_result( $pro_query, $get_tax_products_id, $all_variations );
		$and_condition_group[]  = 'title_sku';
		$only_matched_child_ids = $iterate_products_id;
		if($all_variations == false){
			if(isset($iterate_products_id[0])){
				$products_id = array_merge($iterate_products_id[0], array_keys($iterate_products_id));
			}else{
				$products_id = array_keys($iterate_products_id);
			}
		}
		
		$products_id         = array_merge( $products_id, $iterate_products_id );
	}
}




if(!empty($get_tax_products_id)){

	if ( ! empty( $products_id ) ) {
		/*
		$temp_intersect_product_ids = array();
		foreach($get_tax_products_id as $product_ids_key){
			if(in_array($product_ids_key, $products_id)){
				$temp_intersect_product_ids[] = $product_ids_key;
			}
		} */

		$cat_products_id = array_intersect($get_tax_products_id, $products_id);
		// $products_id = array_merge( $products_id, $temp_intersect_product_ids );
	}else{

		$cat_products_id = array_merge( $products_id, $get_tax_products_id );

	}
	// $products_id = array_merge( $products_id, $get_tax_products_id );
	// $cat_products_id = array_intersect($get_tax_products_id, $products_id);

}


if ( in_array( 'categories', $and_condition_group ) && in_array( 'title_sku', $and_condition_group ) && ! empty( $get_tax_products_id ) && ! empty( $products_id ) ) {
	$products_id = $cat_products_id;
} elseif ( in_array( 'categories', $and_condition_group ) && in_array( 'title_sku', $and_condition_group ) ) {
	if(empty($get_tax_products_id) || empty( $products_id )){
		$products_id = array();
	}
} elseif ( in_array( 'categories', $and_condition_group ) && ! in_array( 'title_sku', $and_condition_group ) ) {
	$products_id = $cat_products_id;
		}

if ( ! empty( $products_id ) ) {
	$products_id = array_unique($products_id);
	
	
	$product_args['post__in'] = $products_id;
}


if ( ! empty( $tax_query ) ) {
	$product_args['tax_query'] = $tax_query;
}



if ( isset( $_POST['search_type'] ) && $_POST['search_type'] == 'show-all' ) {
	$product_query = new WP_Query( $product_args );
} elseif ( ! empty( $products_id ) || ! empty( $tax_query ) ) {
	$product_query = new WP_Query( $product_args );
}

if ( $product_query && $product_query->have_posts() ) {
	ob_start();
?>
	<form name="bulk_editor" id="bulk-editor-save" method="post" action="" onkeydown="if(event.keyCode === 13) { return false; }">
		<input type="hidden" name="action" value="save_product_bulk_edit" />
		<input type="hidden" name="security" value="<?php echo wp_create_nonce( 'ajax-security' ); ?>" />
		<div class="our-pro-bar">

			<button class="n-btn save-bulk-edit" type="submit"><?php echo esc_html( 'Save Changes', 'bsd-split-pay-stripe-connect-woo' ); ?></button>
			<?php
			$total_pages = $product_query->max_num_pages;
			$big         = 999999999; // need an unlikely integer
			$total_text       = '';
			$total_variations = 0;

			$total_products = 0;
			if ( $total_pages > 1 ) {
				$current_page = max( 1, $page );

				$pages = paginate_links(array(
					'base'      => str_replace( $big, '%#%', esc_url( get_pagenum_link( $big ) ) ),
					'format'    => '?paged=%#%',
					'current'   => $current_page,
					'total'     => $total_pages,
					'prev_text' => esc_html( '«', 'bsd-split-pay-stripe-connect-woo' ),
					'next_text' => esc_html( '»', 'bsd-split-pay-stripe-connect-woo' ),
					'type'      => 'array',
				));
				if ( is_array( $pages ) ) {
					$paged = ( get_query_var( 'paged' ) == 0 ) ? 1 : get_query_var( 'paged' );
					echo '<ul class="pagination">';
					foreach ( $pages as $page ) {
						echo "<li>$page</li>";
					}
					echo '</ul>';
				}
			}
			$total_products = $product_query->found_posts;
			?>
			<div class="result-coutn"><?php echo esc_html( $total_products . ' records found', 'bsd-split-pay-stripe-connect-woo' ); ?></div>
		</div>
		<div class="our-pro-table__cover">
			<div class="loader-block result-loader">
				<div class="loader-pro first-bar"></div>
				<div class="loader-pro second-bar"></div>
				<div class="loader-pro third-bar"></div>
			</div>
			<table class="our-pro-table" cellspacing="0" cellpadding="0">
				<tr>
					<th class="product-th"><?php echo esc_html( 'Product', 'bsd-split-pay-stripe-connect-woo' ); ?></th>
					<th class="attribute-th"><?php echo esc_html( 'Variation / Attribute', 'bsd-split-pay-stripe-connect-woo' ); ?></th>
					<th class="connected-th"> 
						<a href="javascript:void(0);" class="edit-item connect_stripe_account_modal_open">
							<img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit-white.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
						</a>
						<span> 
							<?php echo esc_html( 'Connected Stripe Account', 'bsd-split-pay-stripe-connect-woo' ); ?>
						</span> 
						
					</th>
					<th class="transfer-th">
						<a href="javascript:void(0);" class="edit-item transfer_type_modal_open">
							<img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit-white.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
						</a>
						<span>
							<?php echo esc_html( 'Transfer Type', 'bsd-split-pay-stripe-connect-woo' ); ?>
						</span>
						
					</th>
					<th class="value-th">
						<a href="javascript:void(0);" class="edit-item value_modal_open">
							<img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit-white.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
						</a>
						<span>
							<?php echo esc_html( 'Value', 'bsd-split-pay-stripe-connect-woo' ); ?>
						</span>
					</th>
					<th class="shipping-th">
						<a href="javascript:void(0);" class="edit-item shipping_transfer_type_modal_open">
							<img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit-white.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
						</a>
						<span>
							<?php echo esc_html( 'Shipping Transfer Type', 'bsd-split-pay-stripe-connect-woo' ); ?>
						</span>
					</th>
					<th class="value2-th">
						<a href="javascript:void(0);" class="edit-item shipping_transfer_value_modal_open">
							<img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit-white.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
						</a>
						<span>
							<?php echo esc_html( 'Value', 'bsd-split-pay-stripe-connect-woo' ); ?>
						</span>
					</th>
					<th class="category-th"><?php echo esc_html( 'Category', 'bsd-split-pay-stripe-connect-woo' ); ?></th>
					<th class="sku-th"><?php echo esc_html( 'SKU', 'bsd-split-pay-stripe-connect-woo' ); ?></th>
				</tr>
				<?php


				$odd_even = 1;
				while ( $product_query->have_posts() ) :
					$product_query->the_post();

					$post_id  = get_the_ID();
					$product  = wc_get_product( $post_id );

					$cat_name = array();
					$prod_cat = get_the_terms( $post_id, 'product_cat' );
					foreach ( $prod_cat as $cat ) {
						$cat_name[] = $cat->name;
					}
					$sku          = $product->get_sku();
					$product_type = $product->get_type();

					if ( $product_type == 'simple' ) {

						$_bsd_spscwt_product_connected_account = get_post_meta( $post_id, '_bsd_spscwt_product_connected_account', true );

						if ( ! empty( $_bsd_spscwt_product_connected_account ) ) {
							$_bsd_spscwt_product_type                      = get_post_meta( $post_id, '_bsd_spscwt_product_type', true );
							$_stripe_connect_split_pay_transfer_percentage = get_post_meta( $post_id, '_stripe_connect_split_pay_transfer_percentage', true );
							$_bsd_spscwt_product_amount                    = get_post_meta( $post_id, '_bsd_spscwt_product_amount', true );

							$_bsd_spscwt_shipping_type     = get_post_meta( $post_id, '_bsd_spscwt_shipping_type', true );
							$_bsd_prod_shipping_percentage = get_post_meta( $post_id, '_bsd_prod_shipping_percentage', true );
							$_bsd_prod_shipping_amount     = get_post_meta( $post_id, '_bsd_spscwt_shipping_amount', true );
							$last_row_counter              = 1;
							$total_rows_counter            = count( $_bsd_spscwt_product_connected_account );
							foreach ( $_bsd_spscwt_product_connected_account as $bsppcak => $bsppcav ) {
				?>
								<input type="hidden" name="product_type[<?php echo $post_id; ?>]" value="<?php echo $product_type; ?>" />

								<?php
								if ( $last_row_counter == 1 ) {
								?>
									<tr odd_even="<?php echo $odd_even; ?>" class="simple-product-tr <?php echo ( $total_rows_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?> <?php echo ( $odd_even % 2 == 1 ) ? 'odd ' : 'even'; ?>" >
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border variable-td-border-bottom" rowspan="<?php echo $total_rows_counter; ?>">
											<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank">
												<?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?>
											</a>
										</td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> text-center variable-td-border-bottom" rowspan="<?php echo $total_rows_counter; ?>"><?php echo esc_html( 'Simple product', 'bsd-split-pay-stripe-connect-woo' ); ?></td>
										<td class="select_account_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_connected_account[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" id="sspscwsca_select_<?php echo $bsppcak; ?>" class="sspscwsca_select">
													<?php

													if ( ! empty( $get_accounts ) ) {
													?>
														<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														<?php
														foreach ( $get_accounts as $gak ) {
														?>
															<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $bsppcav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
															<?php
														}
													}
													?>

												</select>


												<div class="edit-form-btns select_account_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_account_id_wrapper"><?php echo $bsppcav; ?></div>
										</td>

										<td class="prod_selected_tt_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_type[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $post_id . '_' . $bsppcak; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage" <?php echo ( 'percentage' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="amount" <?php echo ( 'amount' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
												</select>
												<div class="edit-form-btns prod_selected_tt_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selecte_tt_wrapper">
												<?php
												if ( $_bsd_spscwt_product_type[ $bsppcak ] == 'percentage' ) {
													esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
												} elseif ( $_bsd_spscwt_product_type[ $bsppcak ] == 'amount' ) {
													esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
												}
												?>
											</div>
										</td>
										<td class="prod_tv_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $post_id . '_' . $bsppcak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $post_id . '_' . $bsppcak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $bsppcak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />
												<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $post_id . '_' . $bsppcak; ?>' name='_bsd_spscwt_product_amount[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo $_bsd_spscwt_product_amount[ $bsppcak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $_bsd_spscwt_product_type[ $bsppcak ] ) || 'percentage' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />
												<div class="edit-form-btns prod_tv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_transfer_value_wrapper">
												<?php
												if ( $_bsd_spscwt_product_type[ $bsppcak ] == 'percentage' ) {
													echo $_stripe_connect_split_pay_transfer_percentage[ $bsppcak ];
												} else {
													echo $_bsd_spscwt_product_amount[ $bsppcak ];
												}
												?>
											</div>
										</td>
										<td class="prod_selected_st_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="bsd_spscwt_shipping_type[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $post_id . '_' . $bsppcak; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage" <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'percentage' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
													<option value="amount" <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'amount' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
												</select>

												<div class="edit-form-btns prod_selected_st_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_type_wrapper">
												<?php
												if ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'percentage' ) {
													esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
												} elseif ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'amount' ) {
													esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
												}
												?>
											</div>
										</td>
										<td class="prod_stv_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $post_id . '_' . $bsppcak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $post_id . '_' . $bsppcak; ?>' name='bsd_prod_shipping_percentage[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $bsppcak ] ) ) ? $_bsd_prod_shipping_percentage[ $bsppcak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'amount' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />

												<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $post_id . '_' . $bsppcak; ?>' name='bsd_prod_shipping_amount[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_amount[ $bsppcak ] ) ) ? $_bsd_prod_shipping_amount[ $bsppcak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $_bsd_spscwt_shipping_type[ $bsppcak ] ) || 'percentage' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ) ? 'bsd_hidden' : ''; ?>" />
												<div class="edit-form-btns prod_stv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_digit_wrapper">
												<?php
												if ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'percentage' ) {
													echo $_bsd_prod_shipping_percentage[ $bsppcak ];
												} else {
													echo $_bsd_prod_shipping_amount[ $bsppcak ];
												}
												?>
											</div>
										</td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $sku, 'bsd-split-pay-stripe-connect-woo' ); ?></td>
									</tr>
									<?php
								} else {
								?>
									<tr odd_even="<?php echo $odd_even; ?>" class="simple-product-tr <?php echo ( $total_rows_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?> <?php echo ( $odd_even % 2 == 1 ) ? 'odd ' : 'even'; ?>">
										<!-- <td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> text-center"><?php echo esc_html( 'Simple product', 'bsd-split-pay-stripe-connect-woo' ); ?></td> -->
										<td class="select_account_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_connected_account[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" id="sspscwsca_select_<?php echo $bsppcak; ?>" class="sspscwsca_select">
													<?php

													if ( ! empty( $get_accounts ) ) {
													?>
														<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														<?php
														foreach ( $get_accounts as $gak ) {
														?>
															<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $bsppcav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
															<?php
														}
													}
													?>

												</select>


												<div class="edit-form-btns select_account_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_account_id_wrapper"><?php echo $bsppcav; ?></div>
										</td>

										<td class="prod_selected_tt_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_type[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $post_id . '_' . $bsppcak; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage" <?php echo ( 'percentage' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="amount" <?php echo ( 'amount' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
												</select>
												<div class="edit-form-btns prod_selected_tt_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selecte_tt_wrapper">
												<?php
												if ( $_bsd_spscwt_product_type[ $bsppcak ] == 'percentage' ) {
													esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
												} elseif ( $_bsd_spscwt_product_type[ $bsppcak ] == 'amount' ) {
													esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
												}
												?>
											</div>
										</td>
										<td class="prod_tv_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $post_id . '_' . $bsppcak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $post_id . '_' . $bsppcak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $bsppcak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />
												<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $post_id . '_' . $bsppcak; ?>' name='_bsd_spscwt_product_amount[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo $_bsd_spscwt_product_amount[ $bsppcak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $_bsd_spscwt_product_type[ $bsppcak ] ) || 'percentage' == $_bsd_spscwt_product_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />
												<div class="edit-form-btns prod_tv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_transfer_value_wrapper">
												<?php
												if ( $_bsd_spscwt_product_type[ $bsppcak ] == 'percentage' ) {
													echo $_stripe_connect_split_pay_transfer_percentage[ $bsppcak ];
												} else {
													echo $_bsd_spscwt_product_amount[ $bsppcak ];
												}
												?>
											</div>
										</td>
										<td class="prod_selected_st_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="bsd_spscwt_shipping_type[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $post_id . '_' . $bsppcak; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage" <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'percentage' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
													<option value="amount" <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'amount' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
												</select>

												<div class="edit-form-btns prod_selected_st_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_type_wrapper">
												<?php
												if ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'percentage' ) {
													esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
												} elseif ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'amount' ) {
													esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
												}
												?>
											</div>
										</td>
										<td class="prod_stv_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $post_id . '_' . $bsppcak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $post_id . '_' . $bsppcak; ?>' name='bsd_prod_shipping_percentage[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $bsppcak ] ) ) ? $_bsd_prod_shipping_percentage[ $bsppcak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $_bsd_spscwt_shipping_type[ $bsppcak ] ) && 'amount' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ? 'bsd_hidden' : ''; ?>" />

												<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $post_id . '_' . $bsppcak; ?>' name='bsd_prod_shipping_amount[<?php echo $post_id; ?>][<?php echo $bsppcak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_amount[ $bsppcak ] ) ) ? $_bsd_prod_shipping_amount[ $bsppcak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $_bsd_spscwt_shipping_type[ $bsppcak ] ) || 'percentage' == $_bsd_spscwt_shipping_type[ $bsppcak ] ) ) ? 'bsd_hidden' : ''; ?>" />
												<div class="edit-form-btns prod_stv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_digit_wrapper">
												<?php
												if ( $_bsd_spscwt_shipping_type[ $bsppcak ] == 'percentage' ) {
													echo $_bsd_prod_shipping_percentage[ $bsppcak ];
												} else {
													echo $_bsd_prod_shipping_amount[ $bsppcak ];
												}
												?>
											</div>
										</td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $sku, 'bsd-split-pay-stripe-connect-woo' ); ?></td>
									</tr>
									<?php
								}
								?>

								<?php
								++$last_row_counter;
							}
						}
						if ( empty( $_bsd_spscwt_product_connected_account ) ) {
							?>
							<input type="hidden" name="product_type[<?php echo $post_id; ?>]" value="<?php echo $product_type; ?>" />
							<tr odd_even="<?php echo $odd_even; ?>" class="simple-product-tr border-bottom-1 <?php echo ( $odd_even % 2 == 1 ) ? 'odd ' : 'even'; ?>">
								<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border variable-td-border-bottom" rowspan="1">
									<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank">
										<?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?>
									</a>
								</td>
								<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( 'Simple product', 'bsd-split-pay-stripe-connect-woo' ); ?></td>
								<td class="select_account_td_wrapper edit-item-parent">
									<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
										<select name="_bsd_spscwt_product_connected_account[<?php echo $post_id; ?>][0]" id="sspscwsca_select_0" class="sspscwsca_select">
											<?php

											if ( ! empty( $get_accounts ) ) {
											?>
												<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
												<?php
												foreach ( $get_accounts as $gak ) {
												?>
													<option value="<?php echo trim($gak['bsd_account_id']); ?>"><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
													<?php
												}
											}
											?>

										</select>


										<div class="edit-form-btns select_account_btns">
											<button class="edit-form-ok-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
									<div class="selected_account_id_wrapper"></div>
								</td>

								<td class="prod_selected_tt_td_wrapper edit-item-parent">
									<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
										<select name="_bsd_spscwt_product_type[<?php echo $post_id; ?>][0]" class="bsd_spscwt_type" id="bsd_spscwt_type_zero">
											<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
											<option value="percentage"><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
											<option value="amount"><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
										</select>
										<div class="edit-form-btns prod_selected_tt_btns">
											<button class="edit-form-ok-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
									<div class="selecte_tt_wrapper"></div>
								</td>
								<td class="prod_tv_td_wrapper edit-item-parent">
									<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="zero"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
										<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_zero' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $post_id; ?>][0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_input" />
										<input type='number' min='0' step=".01" id='bsd_spscwt_amount_zero' name='_bsd_spscwt_product_amount[<?php echo $post_id; ?>][0]' value="" placeholder="e.g. 20" class="bsd_spscwt_amount bsd_hidden" />
										<div class="edit-form-btns prod_tv_btns">
											<button class="edit-form-ok-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
									<div class="selected_transfer_value_wrapper"></div>
								</td>
								<td class="prod_selected_st_td_wrapper edit-item-parent">

									<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
										<select name="bsd_spscwt_shipping_type[<?php echo $post_id; ?>][0]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_zero">
											<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
											<option value="percentage"><?php echo esc_html( 'Percentage' ); ?></option>
											<option value="amount"><?php echo esc_html( 'Fixed Amount' ); ?></option>
										</select>

										<div class="edit-form-btns prod_selected_st_btns">
											<button class="edit-form-ok-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>

									<div class="selected_shipping_type_wrapper"></div>
								</td>
								<td class="prod_stv_td_wrapper edit-item-parent">

									<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="zero"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
										<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_zero' name='bsd_prod_shipping_percentage[<?php echo $post_id; ?>][0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input" />

										<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_zero' name='bsd_prod_shipping_amount[<?php echo $post_id; ?>][0]' value="" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount bsd_hidden" />
										<div class="edit-form-btns prod_stv_btns">
											<button class="edit-form-ok-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
												<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>

									<div class="selected_shipping_digit_wrapper"></div>
								</td>
								<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
								<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $sku, 'bsd-split-pay-stripe-connect-woo' ); ?></td>
							</tr>
							<?php
						}
					}

					if ( $product_type == 'variable' ) {
						$variations                   = $product->get_available_variations();
						$variation_counter            = count( $variations );
						$total_variations             = $total_variations + $variation_counter;
						$first_td_counter             = 1;
						$total_more_then_one_accounts = 0;
						if ( ! empty( $variations ) ) {
							$variation_td_counter = 1;
							$first_td_rowspan     = $variation_counter;
							foreach ( $variations as $variation ) {
								$variation_id = $variation['variation_id'];

								if ( ! $all_variations && isset( $only_matched_child_ids[ $post_id ] ) && ! in_array( $variation_id, $only_matched_child_ids[ $post_id ] ) ) {
									$first_td_rowspan = $first_td_rowspan - 1;
									$total_variations = $total_variations - 1;
									continue;
								}
								$connected_account         = get_post_meta( $variation_id, '_bsd_spscwt_product_connected_account', true );
								$connected_account_counter = is_array( $connected_account ) ? count( $connected_account ) : 0;
								// $first_td_rowspan          = $first_td_rowspan + $connected_account_counter;
								if ( $connected_account_counter > 1 ) {
									$total_more_then_one_accounts = $total_more_then_one_accounts + ( $connected_account_counter - 1 );
								}
							}
							$first_td_rowspan = $first_td_rowspan + $total_more_then_one_accounts;

							foreach ( $variations as $variation ) {
								$variation_id = $variation['variation_id'];

								if ( ! $all_variations && isset( $only_matched_child_ids[ $post_id ] ) && ! in_array( $variation_id, $only_matched_child_ids[ $post_id ] ) ) {

									continue;
								}
									$connected_account                             = get_post_meta( $variation_id, '_bsd_spscwt_product_connected_account', true );
									$connected_product_type                        = get_post_meta( $variation_id, '_bsd_spscwt_product_type', true );
									$product_amount                                = get_post_meta( $variation_id, '_bsd_spscwt_product_amount', true );
									$_stripe_connect_split_pay_transfer_percentage = get_post_meta( $variation_id, '_stripe_connect_split_pay_transfer_percentage', true );

									/* shipping */
									$connected_shipping_type       = get_post_meta( $variation_id, '_bsd_spscwt_shipping_type', true );
									$shipping_amount               = get_post_meta( $variation_id, '_bsd_prod_shipping_amount', true );
									$_bsd_prod_shipping_percentage = get_post_meta( $variation_id, '_bsd_prod_shipping_percentage', true );

									$connected_account_counter    = is_array( $connected_account ) ? count( $connected_account ) : 0;
									$connected_account_td_counter = 1;
									$last_row_counter             = 1;
									if ( $connected_account_counter ) {
									foreach ( $connected_account as $cak => $cav ) {
										?>
	
											<input type="hidden" name="product_type[<?php echo $variation_id; ?>]" value="<?php echo $product_type; ?>" />
	
										<?php
										if ( $first_td_counter == 1 && $variation_td_counter == 1 && $connected_account_td_counter == 1 ) {
							?>
												<tr total_coonected_accounts="<?php echo $total_more_then_one_accounts; ?>" condition="<?php echo 'first_td_counter == 1 && variation_td_counter == 1 && connected_account_td_counter == 1'; ?>" product_amount="<?php echo json_encode( $product_amount ); ?>" odd_even="<?php echo $odd_even; ?>" connected_account_data="<?php echo json_encode( $connected_account ); ?>" variation_id="<?php echo $variation_id; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
													<td rowspan="<?php echo $first_td_rowspan; ?>" class="variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border">
														<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank"><?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?></a>
								</td>
													<td class="variable-td-border-bottom text-center <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="<?php echo $connected_account_counter; ?>"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>
	
													<td class="select_account_td_wrapper edit-item-parent">
														<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
									<div class="edit-form">
															<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $variation_id . '_' . $cak; ?>" class="sspscwsca_select">
											<?php

											if ( ! empty( $get_accounts ) ) {
											?>
												<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
												<?php
												foreach ( $get_accounts as $gak ) {
												?>
																		<option value="<?php echo $gak['bsd_account_id']; ?>" <?php echo ( $gak['bsd_account_id'] == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
													<?php
												}
											}
											?>

										</select>


										<div class="edit-form-btns select_account_btns">
											<button class="edit-form-ok-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
														<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
								</td>

													<td class="prod_selected_tt_td_wrapper edit-item-parent">
	
														<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
									<div class="edit-form">
															<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
										</select>
										<div class="edit-form-btns prod_selected_tt_btns">
											<button class="edit-form-ok-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
	
														<div class="selecte_tt_wrapper">
															<?php
															if ( $connected_product_type[ $cak ] == 'percentage' ) {
																esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
															} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
																esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
															}
															?>
														</div>
								</td>
	
													<td class="prod_tv_td_wrapper edit-item-parent">
	
														<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
									<div class="edit-form">
															<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
															<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
										<div class="edit-form-btns prod_tv_btns">
											<button class="edit-form-ok-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>
														<div class="selected_transfer_value_wrapper">
															<?php
															if ( $connected_product_type[ $cak ] == 'percentage' ) {
															?>
																<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
																<?php
															} else {
															?>
																<?php echo $product_amount[ $cak ]; ?>
																<?php
															}
															?>
														</div>
								</td>

													<td class="prod_selected_st_td_wrapper edit-item-parent">
														<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
															<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
																<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
										</select>

										<div class="edit-form-btns prod_selected_st_btns">
											<button class="edit-form-ok-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>

														<div class="selected_shipping_type_wrapper">
															<?php
															if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
																esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
															} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
																esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
															}
															?>
														</div>
								</td>

													<td class="prod_stv_td_wrapper edit-item-parent">
	
	
														<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
									<div class="edit-form">
															<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
															<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $cak ] ) ) ? 'bsd_hidden' : ''; ?>" />
										<div class="edit-form-btns prod_stv_btns">
											<button class="edit-form-ok-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
											<button class="edit-form-cancle-btn" type="button">
																	<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
											</button>
										</div>
									</div>

														<div class="selected_shipping_digit_wrapper">
															<?php
															if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															?>
																<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
																<?php
															} else {
															?>
																<?php echo $shipping_amount[ $cak ]; ?>
																<?php
															}
															?>
														</div>
								</td>
								<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
													<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
							</tr>
							<?php
								}
						?>

										<?php
										if ( $first_td_counter == 1 && $variation_td_counter == 1 && $connected_account_td_counter > 1 ) {
										?>
												<tr condition="<?php echo 'first_td_counter == 1 && variation_td_counter == 1 && connected_account_td_counter > 1'; ?>" product_amount="<?php echo json_encode( $product_amount ); ?>" odd_even="<?php echo $odd_even; ?>" connected_account_data="<?php echo json_encode( $connected_account ); ?>" variation_id="<?php echo $variation_id; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
												<td rowspan="<?php echo $first_td_rowspan; ?>" class="variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border">
													<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank"><?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?></a>
												</td>
												<td class="variable-td-border-bottom text-center <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="<?php echo $connected_account_counter; ?>"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>

												<td class="select_account_td_wrapper  edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $variation_id . '_' . $cak; ?>" class="sspscwsca_select">
															<?php

															if ( ! empty( $get_accounts ) ) {
															?>
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<?php
																foreach ( $get_accounts as $gak ) {
																?>
																	<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
																	<?php
																}
															}
															?>

														</select>


														<div class="edit-form-btns select_account_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
												</td>

												<td class="prod_selected_tt_td_wrapper  edit-item-parent">

													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														</select>
														<div class="edit-form-btns prod_selected_tt_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selecte_tt_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_tv_td_wrapper  edit-item-parent">

													<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_tv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_transfer_value_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $product_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="prod_selected_st_td_wrapper  edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
															<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
														</select>

														<div class="edit-form-btns prod_selected_st_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_type_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_stv_td_wrapper edit-item-parent">


													<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $cak ] ) ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_stv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_digit_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $shipping_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
											</tr>
											<?php
										}
										?>

										<?php
										if ( $first_td_counter == 1 && $variation_td_counter > 1 && $connected_account_td_counter == 1 ) {
										?>
											<tr condition="<?php echo 'first_td_counter == 1 && variation_td_counter > 1 && connected_account_td_counter == 1'; ?>" product_amount="<?php echo json_encode( $product_amount ); ?>" odd_even="<?php echo $odd_even; ?>" connected_account_data="<?php echo json_encode( $connected_account ); ?>" variation_id="<?php echo $variation_id; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
												<td rowspan="<?php echo $first_td_rowspan; ?>" class="variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border">
													<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank"><?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?></a>
												</td>
												<td class="variable-td-border-bottom text-center <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="<?php echo $connected_account_counter; ?>"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>

												<td class="select_account_td_wrapper  edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $variation_id . '_' . $cak; ?>" class="sspscwsca_select">
															<?php

															if ( ! empty( $get_accounts ) ) {
															?>
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<?php
																foreach ( $get_accounts as $gak ) {
																?>
																	<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
																	<?php
																}
															}
															?>

														</select>


														<div class="edit-form-btns select_account_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
												</td>

												<td class="prod_selected_tt_td_wrapper  edit-item-parent">

													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														</select>
														<div class="edit-form-btns prod_selected_tt_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selecte_tt_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_tv_td_wrapper  edit-item-parent">

													<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_tv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_transfer_value_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $product_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="prod_selected_st_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
															<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
														</select>

														<div class="edit-form-btns prod_selected_st_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_type_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_stv_td_wrapper edit-item-parent">


													<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $bsppcak ] ) ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_stv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_digit_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $shipping_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
											</tr>
											<?php
										}
										?>

										<?php
										if ( $first_td_counter > 1 && $variation_td_counter == 1 && $connected_account_td_counter > 1 ) {
										?>
											<tr condition="<?php echo 'first_td_counter > 1 && variation_td_counter == 1 && connected_account_td_counter > 1'; ?>" variation_id="<?php echo $variation_id; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
												<td class="select_account_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="" title="" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $cak; ?>" class="sspscwsca_select">
															<?php

															if ( ! empty( $get_accounts ) ) {
															?>
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<?php
																foreach ( $get_accounts as $gak ) {
																?>
																	<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
																	<?php
																}
															}
															?>

														</select>


														<div class="edit-form-btns select_account_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
												</td>
												<td class="prod_selected_tt_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														</select>
														<div class="edit-form-btns prod_selected_tt_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selecte_tt_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_tv_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_tv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_transfer_value_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $product_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="prod_selected_st_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>  
															<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
															<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
														</select>

														<div class="edit-form-btns prod_selected_st_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_type_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_stv_td_wrapper edit-item-parent">


													<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $cak ] ) ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_stv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_digit_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $shipping_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
											</tr>
											<?php
										}
										?>


										<?php
										if ( $first_td_counter > 1 && $variation_td_counter > 1 && $connected_account_td_counter == 1 ) {
										?>
											<tr condition="<?php echo 'first_td_counter > 1 && variation_td_counter > 1 && connected_account_td_counter == 1'; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
													<td class="text-center variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="<?php /* echo $connected_account_counter; */ ?>"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>
												<td class="select_account_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="" title="" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $cak; ?>" class="sspscwsca_select">
															<?php

															if ( ! empty( $get_accounts ) ) {
															?>
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<?php
																foreach ( $get_accounts as $gak ) {
																?>
																	<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
																	<?php
																}
															}
															?>

														</select>


														<div class="edit-form-btns select_account_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
												</td>
												<td class="prod_selected_tt_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														</select>
														<div class="edit-form-btns prod_selected_tt_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selecte_tt_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>
												<td class="prod_tv_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_tv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_transfer_value_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $product_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="prod_selected_st_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
															<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
														</select>

														<div class="edit-form-btns prod_selected_st_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_type_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_stv_td_wrapper edit-item-parent">


													<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $cak ] ) ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_stv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_digit_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $shipping_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
											</tr>
											<?php
										}
										?>

										<?php
										if ( $first_td_counter > 1 && $variation_td_counter > 1 && $connected_account_td_counter > 1 ) {
										?>
											<tr condition="<?php echo 'first_td_counter > 1 && variation_td_counter > 1 && connected_account_td_counter > 1'; ?>" first_td_counter="<?php echo $first_td_counter; ?>" variation_td_counter="<?php echo $variation_td_counter; ?>" connected_account_td_counter="<?php echo $connected_account_td_counter; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> <?php echo ( $connected_account_counter == $last_row_counter ) ? 'border-bottom-1' : ''; ?>">
													<td class="text-center variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="<?php /* echo $connected_account_counter; */ ?>"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>
												<td class="select_account_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="" title="" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" id="sspscwsca_select_<?php echo $cak; ?>" class="sspscwsca_select">
															<?php

															if ( ! empty( $get_accounts ) ) {
															?>
																<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
																<?php
																foreach ( $get_accounts as $gak ) {
																?>
																	<option value="<?php echo trim($gak['bsd_account_id']); ?>" <?php echo ( trim($gak['bsd_account_id']) == $cav ) ? "selected='selected'" : ''; ?>><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
																	<?php
																}
															}
															?>

														</select>


														<div class="edit-form-btns select_account_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_account_id_wrapper"><?php echo $cav; ?></div>
												</td>
												<td class="prod_selected_tt_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( 'percentage' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="amount" <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														</select>
														<div class="edit-form-btns prod_selected_tt_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selecte_tt_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_product_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>
												<td class="prod_tv_td_wrapper edit-item-parent">

													<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ( 'amount' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_' . $cak; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo $product_amount[ $cak ]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ( empty( $connected_product_type[ $cak ] ) || 'percentage' == $connected_product_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_tv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>
													<div class="selected_transfer_value_wrapper">
														<?php
														if ( $connected_product_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_stripe_connect_split_pay_transfer_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $product_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>

												<td class="prod_selected_st_td_wrapper edit-item-parent">
													<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][<?php echo $cak; ?>]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_' . $cak; ?>">
															<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
															<option value="percentage" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'percentage' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Percentage' ); ?></option>
															<option value="amount" <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? "selected='selected'" : ''; ?>><?php echo esc_html( 'Fixed Amount' ); ?></option>
														</select>

														<div class="edit-form-btns prod_selected_st_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_type_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
															esc_attr_e( 'Percentage', 'bsd-split-pay-stripe-connect-woo' );
														} elseif ( $connected_shipping_type[ $cak ] == 'amount' ) {
															esc_attr_e( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' );
														}
														?>
													</div>
												</td>

												<td class="prod_stv_td_wrapper edit-item-parent">


													<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_' . $cak; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
													<div class="edit-form">
														<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $_bsd_prod_shipping_percentage[ $cak ] ) ) ? $_bsd_prod_shipping_percentage[ $cak ] : ''; ?>" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input <?php echo ( isset( $connected_shipping_type[ $cak ] ) && 'amount' == $connected_shipping_type[ $cak ] ) ? 'bsd_hidden' : ''; ?>" />
														<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_' . $cak; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][<?php echo $cak; ?>]' value="<?php echo ( isset( $shipping_amount[ $cak ] ) ) ? $shipping_amount[ $cak ] : ''; ?>" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount <?php echo ( ( empty( $connected_shipping_type[ $cak ] ) || 'percentage' == $connected_shipping_type[ $cak ] ) ) ? 'bsd_hidden' : ''; ?>" />
														<div class="edit-form-btns prod_stv_btns">
															<button class="edit-form-ok-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
															<button class="edit-form-cancle-btn" type="button">
																<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
															</button>
														</div>
													</div>

													<div class="selected_shipping_digit_wrapper">
														<?php
														if ( $connected_shipping_type[ $cak ] == 'percentage' ) {
														?>
															<?php echo $_bsd_prod_shipping_percentage[ $cak ]; ?>
															<?php
														} else {
														?>
															<?php echo $shipping_amount[ $cak ]; ?>
															<?php
														}
														?>
													</div>
												</td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
												<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
											</tr>
											<?php
										}
										?>


										<?php
										++$first_td_counter;
										++$connected_account_td_counter;
										++$last_row_counter;
									}
								}
								if ( empty( $connected_account ) ) {
									?>
									<input type="hidden" name="product_type[<?php echo $variation_id; ?>]" value="<?php echo $product_type; ?>" />

									<tr condition="No Account found" variation_id="<?php echo $variation_id; ?>" class="variable-product-tr <?php echo ( $odd_even % 2 == 0 ) ? 'even' : 'odd'; ?> border-bottom-1">
									<?php
									if ( $first_td_counter == 0 || $first_td_counter == 1) {
										?>
										<td rowspan="1" class="variable-td-border-bottom <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?> td-right-border">
											<a href="<?php echo get_edit_post_link( $post_id ); ?>" target="_blank"><?php echo esc_html( get_the_title(), 'bsd-split-pay-stripe-connect-woo' ); ?></a>
										</td>
										<?php
									}
									?>
											
										<td class="variable-td-border-bottom text-center <?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>" rowspan="1"><?php echo ucfirst( implode( '<br>', $variation['attributes'] ) ); ?></td>

										<td class="select_account_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_connected_account[<?php echo $variation_id; ?>][0]" id="sspscwsca_select_<?php echo $variation_id . '_0'; ?>" class="sspscwsca_select">
													<?php

													if ( ! empty( $get_accounts ) ) {
													?>
														<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
														<?php
														foreach ( $get_accounts as $gak ) {
														?>
															<option value="<?php echo trim($gak['bsd_account_id']); ?>"><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
															<?php
														}
													}
													?>

												</select>


												<div class="edit-form-btns select_account_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_account_id_wrapper"></div>
										</td>

										<td class="prod_selected_tt_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
											<div class="edit-form">
												<select name="_bsd_spscwt_product_type[<?php echo $variation_id; ?>][0]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $variation_id . '_0'; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage"><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="amount"><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
												</select>
												<div class="edit-form-btns prod_selected_tt_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selecte_tt_wrapper"></div>
										</td>

										<td class="prod_tv_td_wrapper edit-item-parent">

											<a href="javascript:void(0);" class="edit-item selected_tt_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_0'; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="Edit" title="Edit" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $variation_id . '_0'; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $variation_id; ?>][0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_input" />
												<input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $variation_id . '_0'; ?>' name='_bsd_spscwt_product_amount[<?php echo $variation_id; ?>][0]' value="" placeholder="e.g. 20" class="bsd_spscwt_amount bsd_hidden" />
												<div class="edit-form-btns prod_tv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>
											<div class="selected_transfer_value_wrapper"></div>
										</td>

										<td class="prod_selected_st_td_wrapper edit-item-parent">
											<a href="javascript:void(0);" class="edit-item"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<select name="bsd_spscwt_shipping_type[<?php echo $variation_id; ?>][0]" class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_<?php echo $variation_id . '_0'; ?>">
													<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
													<option value="percentage"><?php echo esc_html( 'Percentage' ); ?></option>
													<option value="amount"><?php echo esc_html( 'Fixed Amount' ); ?></option>
												</select>

												<div class="edit-form-btns prod_selected_st_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_type_wrapper"></div>
										</td>

										<td class="prod_stv_td_wrapper edit-item-parent">


											<a href="javascript:void(0);" class="edit-item selected_stv_value_wrapper" data-connected_account_index="<?php echo $variation_id . '_0'; ?>"><img src="<?php echo SPP_PLUGIN_URI; ?>assets/edit.svg" alt="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" title="<?php esc_attr_e( 'Edit', 'bsd-split-pay-stripe-connect-woo' ); ?>" /></a>
											<div class="edit-form">
												<input type='number' min='0' max="100" step=".01" id='bsd_prod_shipping_percentage_<?php echo $variation_id . '_0'; ?>' name='bsd_prod_shipping_percentage[<?php echo $variation_id; ?>][0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_shipping_input" />
												<input type='number' min='0' step=".01" id='bsd_prod_shipping_amount_<?php echo $variation_id . '_0'; ?>' name='bsd_prod_shipping_amount[<?php echo $variation_id; ?>][0]' value="" placeholder="e.g. 20" class="bsd_spscwt_shipping_amount bsd_hidden" />
												<div class="edit-form-btns prod_stv_btns">
													<button class="edit-form-ok-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/tick-s.svg" alt="tick" title="<?php esc_attr_e( 'Submit', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
													<button class="edit-form-cancle-btn" type="button">
														<img src="<?php echo SPP_PLUGIN_URI; ?>assets/cross-s.svg" alt="cross" title="<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>" />
													</button>
												</div>
											</div>

											<div class="selected_shipping_digit_wrapper"></div>
										</td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo implode( ', ', $cat_name ); ?></td>
										<td class="<?php echo ( $odd_even % 2 == 1 ) ? 'cream-dark' : 'pink-dark'; ?>"><?php echo esc_html( $variation['sku'], 'bsd-split-pay-stripe-connect-woo' ); ?></td>
									</tr>

									<?php
								}
								++$variation_td_counter;
								
								
							}

							?>

						<?php } ?>


					<?php } ?>

					<?php
					++$odd_even;
				endwhile;
				wp_reset_query();
				wp_reset_postdata();
				?>
			</table>

		</div>

		<!-- The Modal -->
		<div id="connect_stripe_account_modal_id" class="sps-modal">

			<!-- Modal content -->
			<div class="sps-modal-content">
				<div class="sps-modal-header">
					<span class="close close_connect_stripe_account_modal_btn">&times;</span>
					<h2><?php esc_attr_e( 'Bulk Edit Connected Stripe Account', 'bsd-split-pay-stripe-connect-woo' ); ?></h2>
				</div>
				<div class="sps-modal-body">
					<p>
						<?php esc_attr_e( 'This will change to all row\'s connected stripe account.', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</p>
					<label for="bulk_connect_stripe_account"><?php esc_attr_e( 'Connected Stripe Account', 'bsd-split-pay-stripe-connect-woo' ); ?></label>
					<select name="bulk_connect_stripe_account" id="bulk_connect_stripe_account" class="bulk_connect_stripe_account">
						<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
						<?php
							if ( ! empty( $get_accounts ) ) {
								foreach ( $get_accounts as $gak ) {
									?>
									<option value="<?php echo $gak['bsd_account_id']; ?>"><?php echo empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name']; ?></option>
									<?php
								}
							}
						?>
					</select>
				</div>

				<div class="sps-modal-footer">
					<img src="<?php echo SPP_PLUGIN_URI; ?>assets/popup-loader.svg" class="popup-loader" />
					<button class="button button-primary apply_change_btn" type="button">
						<?php esc_attr_e( 'Apply', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
					<button class="button button-secondary cancel_change_btn" type="button">
						<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
				</div>
					
				
			</div>

		</div>

		<!-- The Modal -->
		<div id="account_transfer_type_modal_id" class="sps-modal">

			<!-- Modal content -->
			<div class="sps-modal-content">
				<div class="sps-modal-header">
					<span class="close close_account_transfer_type_modal_btn">&times;</span>
					<h2><?php esc_attr_e( 'Bulk Edit Transfer Type column value', 'bsd-split-pay-stripe-connect-woo' ); ?></h2>
				</div>
				<div class="sps-modal-body">
					<p>
						<?php esc_attr_e( 'This will change to all row\'s Transfer Type column value.', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</p>
					<label for="bulk_transfer_type"><?php esc_attr_e( 'Account Transfer Type', 'bsd-split-pay-stripe-connect-woo' ); ?></label>
					
					<select name="bulk_transfer_type" class="bulk_transfer_type" id="bulk_transfer_type">
						<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
						<option value="percentage"><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
						<option value="amount"><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
					</select>
				</div>

				<div class="sps-modal-footer">
					
					<img src="<?php echo SPP_PLUGIN_URI; ?>assets/popup-loader.svg" class="popup-loader" />

					<button class="button button-primary transfer_type_apply_change_btn" type="button">
						<?php esc_attr_e( 'Apply', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
					<button class="button button-secondary transfer_type_cancel_change_btn" type="button">
						<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
				</div>
					
				
			</div>

		</div>

		<!-- The Modal -->
		<div id="account_transfer_value_modal_id" class="sps-modal">

			<!-- Modal content -->
			<div class="sps-modal-content">
				<div class="sps-modal-header">
					<span class="close close_account_transfer_value_modal_btn">&times;</span>
					<h2><?php esc_attr_e( 'Bulk Edit Transfer value column', 'bsd-split-pay-stripe-connect-woo' ); ?></h2>
				</div>
				<div class="sps-modal-body">
					<p>
						<?php esc_attr_e( 'This will change to all row\'s Transfer Value column value.', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</p>
					<label for="bulk_transfer_value"><?php esc_attr_e( 'Transfer Value', 'bsd-split-pay-stripe-connect-woo' ); ?></label>
					
					<input type='number' min='1'  step=".01" id='bulk_transfer_value' name='bulk_transfer_value' placeholder="e.g. 10" class="bulk_transfer_value" />
				</div>

				<div class="sps-modal-footer">
					<img src="<?php echo SPP_PLUGIN_URI; ?>assets/popup-loader.svg" class="popup-loader" />
					<button class="button button-primary transfer_value_apply_change_btn" type="button">
						<?php esc_attr_e( 'Apply', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
					<button class="button button-secondary transfer_value_cancel_change_btn" type="button">
						<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
				</div>
					
				
			</div>

		</div>


		<!-- The Modal -->
		<div id="shipping_transfer_type_modal_id" class="sps-modal">

			<!-- Modal content -->
			<div class="sps-modal-content">
				<div class="sps-modal-header">
					<span class="close close_shipping_transfer_type_modal_btn">&times;</span>
					<h2><?php esc_attr_e( 'Bulk Edit Transfer value column', 'bsd-split-pay-stripe-connect-woo' ); ?></h2>
				</div>
				<div class="sps-modal-body">
					<p>
						<?php esc_attr_e( 'This will change to all row\'s Shipping Transfer Type column value.', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</p>
					<label for="shipping_bulk_transfer_type"><?php esc_attr_e( 'Shipping Transfer Type', 'bsd-split-pay-stripe-connect-woo' ); ?></label>
					
					<select name="shipping_bulk_transfer_type" class="shipping_bulk_transfer_type" id="shipping_bulk_transfer_type">
						<option value=""><?php esc_attr_e( 'Select', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
						<option value="percentage"><?php echo esc_html__( 'Percentage', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
						<option value="amount"><?php echo esc_html__( 'Fixed Amount', 'bsd-split-pay-stripe-connect-woo' ); ?></option>
					</select>
				</div>

				<div class="sps-modal-footer">
					<img src="<?php echo SPP_PLUGIN_URI; ?>assets/popup-loader.svg" class="popup-loader" />
					<button class="button button-primary shipping_transfer_type_apply_change_btn" type="button">
						<?php esc_attr_e( 'Apply', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
					<button class="button button-secondary shipping_transfer_type_cancel_change_btn" type="button">
						<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
				</div>
					
				
			</div>

		</div>

		<!-- The Modal -->
		<div id="shipping_transfer_value_modal_id" class="sps-modal">

			<!-- Modal content -->
			<div class="sps-modal-content">
				<div class="sps-modal-header">
					<span class="close close_shipping_transfer_value_modal_btn">&times;</span>
					<h2><?php esc_attr_e( 'Bulk Edit Transfer value column', 'bsd-split-pay-stripe-connect-woo' ); ?></h2>
				</div>
				<div class="sps-modal-body">
					<p>
						<?php esc_attr_e( 'This will change to all row\'s Shipping Transfer Value column value.', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</p>
					<label for="shipping_bulk_transfer_value"><?php esc_attr_e( 'Shipping Transfer Value', 'bsd-split-pay-stripe-connect-woo' ); ?></label>
					
					<input type='number' min='1'  step=".01" id='shipping_bulk_transfer_value' name='shipping_bulk_transfer_value' placeholder="e.g. 10" class="shipping_bulk_transfer_value" />
					
				</div>

				<div class="sps-modal-footer">
					<img src="<?php echo SPP_PLUGIN_URI; ?>assets/popup-loader.svg" class="popup-loader" />
					<button class="button button-primary shipping_transfer_value_apply_change_btn" type="button">
						<?php esc_attr_e( 'Apply', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
					<button class="button button-secondary shipping_transfer_value_cancel_change_btn" type="button">
						<?php esc_attr_e( 'Cancel', 'bsd-split-pay-stripe-connect-woo' ); ?>
					</button>
				</div>
					
				
			</div>

		</div>


		<div class="our-pro-bar">
			<button class="n-btn save-bulk-edit" type="submit"><?php echo esc_html( 'Save Changes', 'bsd-split-pay-stripe-connect-woo' ); ?></button>
			<?php
			if ( ! empty( $pages ) && is_array( $pages ) ) {
				$paged = ( get_query_var( 'paged' ) == 0 ) ? 1 : get_query_var( 'paged' );
				echo '<ul class="pagination">';
				foreach ( $pages as $page ) {
					echo "<li>$page</li>";
				}
				echo '</ul>';
			}
			?>
			<div class="result-coutn"><?php echo esc_html( $total_variations . ' variations found in ' . $total_products . ' products', 'bsd-split-pay-stripe-connect-woo' ); ?></div>
			<?php
				$total_text = esc_html( $total_variations . ' variations found in ' . $total_products . ' products', 'bsd-split-pay-stripe-connect-woo' );
			?>
		</div>
	</form>
	<?php
} else { ?>
	<p>No Product Found!</p>
<?php }
$html .= ob_get_contents();
ob_end_clean();
$send_data = array(
	'data' => $html,
	'total_text' => $total_text,
);
wp_send_json_success( $send_data );
die();
