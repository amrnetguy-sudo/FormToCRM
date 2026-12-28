<?php
/**
 * Plugin Name:       Form Sync Core
 * Description:       Sends form submissions (Formidable Forms and Divi's contact form) to Google Sheets, with retries, status tracking and a safe manual purge. Form Sync Pro adds Mailchimp, HubSpot, Kit, ActiveCampaign and Zapier / webhooks.
 * Version:           1.1.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Update URI:        https://tech.amrnetguy.com/form-sync-core
 * Author:            Amr
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       form-sync-core
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

define( 'FSC_VERSION', '1.1.0' );
define( 'FSC_FILE', __FILE__ );
define( 'FSC_DIR', plugin_dir_path( __FILE__ ) );
define( 'FSC_URL', plugin_dir_url( __FILE__ ) );

// Bundled Action Scheduler. If another plugin (e.g. WooCommerce) ships a newer copy, Action Scheduler loads only the newest one.
if ( file_exists( FSC_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once FSC_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}

require_once FSC_DIR . 'includes/class-fsc-util.php';
require_once FSC_DIR . 'includes/class-fsc-crypto.php';
require_once FSC_DIR . 'includes/class-fsc-settings.php';
require_once FSC_DIR . 'includes/class-fsc-license.php';
require_once FSC_DIR . 'includes/class-fsc-db.php';
require_once FSC_DIR . 'includes/class-fsc-scheduler.php';
require_once FSC_DIR . 'includes/class-fsc-submission.php';
require_once FSC_DIR . 'includes/class-fsc-email-check.php';
require_once FSC_DIR . 'includes/class-fsc-chain.php';
require_once FSC_DIR . 'includes/class-fsc-purge.php';
require_once FSC_DIR . 'includes/class-fsc-backfill.php';
require_once FSC_DIR . 'includes/adapters/class-fsc-adapter.php';
require_once FSC_DIR . 'includes/adapters/class-fsc-adapter-formidable.php';
require_once FSC_DIR . 'includes/adapters/class-fsc-adapter-divi.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-result.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-destination.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-google-sheets.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-mailchimp.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-hubspot.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-webhook.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-kit.php';
require_once FSC_DIR . 'includes/destinations/class-fsc-dest-activecampaign.php';
require_once FSC_DIR . 'includes/class-fsc-abilities.php';
require_once FSC_DIR . 'includes/class-fsc-plugin.php';

register_activation_hook( __FILE__, array( 'FSC_Plugin', 'activate' ) );

add_action( 'plugins_loaded', array( 'FSC_Plugin', 'instance' ), 20 );
