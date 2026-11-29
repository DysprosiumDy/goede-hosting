<?php
/**
 * REST controller of the form post type.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST controller of forms: only people who can edit pages read forms. A form is
 * not public content (visitors see the rendered form on a page), and its settings
 * hold addresses and a webhook URL.
 */
class Goede_Hosting_Forms_REST_Controller extends WP_REST_Posts_Controller {

	/**
	 * Listing forms needs edit_pages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return current_user_can( 'edit_pages' ) ? parent::get_items_permissions_check( $request ) : self::forbidden();
	}

	/**
	 * Reading a form needs edit_pages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return current_user_can( 'edit_pages' ) ? parent::get_item_permissions_check( $request ) : self::forbidden();
	}

	/**
	 * The error for people without the rights.
	 *
	 * @return WP_Error
	 */
	private static function forbidden() {
		return new WP_Error( 'rest_forbidden', __( 'Je hebt geen rechten om formulieren te bekijken.', 'goede-hosting' ), array( 'status' => rest_authorization_required_code() ) );
	}
}
