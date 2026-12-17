<?php
/**
 * Plugin Name:       Graph Mail for Microsoft Entra ID
 * Description:       Verschickt alle Mails von WordPress über Microsoft Graph (Exchange Online), mit Mail-Protokoll, Wiederholung und SMTP als Ausweichweg.
 * Version:           1.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Author:            Harald Bäs-Fischlmair
 * Author URI:        https://cdata.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hbaes-entra-graphmail
 * Domain Path:       /languages
 *
 * @package HbaesEntraGraphmail
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HBAES_ENTRA_GRAPHMAIL_VERSION', '1.1.0' );
define( 'HBAES_ENTRA_GRAPHMAIL_FILE', __FILE__ );
define( 'HBAES_ENTRA_GRAPHMAIL_DIR', plugin_dir_path( __FILE__ ) );

require_once HBAES_ENTRA_GRAPHMAIL_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( \Hbaes\EntraGraphmail\Plugin::instanz(), 'aktivieren' ) );
register_deactivation_hook( __FILE__, array( \Hbaes\EntraGraphmail\Plugin::instanz(), 'deaktivieren' ) );

\Hbaes\EntraGraphmail\Plugin::instanz()->starten();
