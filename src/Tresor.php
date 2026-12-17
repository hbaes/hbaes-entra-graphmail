<?php
/**
 * Verschlüsselung gespeicherter Daten (z. B. Inhalte nicht zugestellter Mails) mit AES-256-GCM.
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ver- und entschlüsselt Texte. Der Schlüssel kommt aus der Konstante HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL in wp-config.php,
 * sonst wird er aus den Salts von WordPress abgeleitet. Ändert sich der Schlüssel (z. B. neue Salts), sind gespeicherte
 * Daten nicht mehr lesbar. Ein Datenbank-Dump allein verrät die Inhalte nicht.
 */
final class Tresor {

	/** Konstante für einen eigenen Schlüssel (beliebiger, langer Text). */
	public const KONSTANTE = 'HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL';

	/** Frühere Konstante (Mailversand in Sync for Microsoft Entra ID 2.x), gilt weiter, wenn die neue fehlt. */
	public const KONSTANTE_ALT = 'HBAES_ENTRASYNC_SCHLUESSEL';

	/** Präfix des gespeicherten Formats (Version 1: komprimiert, AES-256-GCM). */
	private const PRAEFIX = 'v1:';

	/** Verfahren für OpenSSL. */
	private const VERFAHREN = 'aes-256-gcm';

	/**
	 * Ob verschlüsselt werden kann (OpenSSL mit AES-256-GCM und zlib vorhanden).
	 *
	 * @return bool
	 */
	public static function verfuegbar(): bool {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'gzcompress' )
			&& in_array( self::VERFAHREN, openssl_get_cipher_methods(), true );
	}

	/**
	 * Ob der Schlüssel aus einer eigenen Konstante kommt (sonst aus den Salts).
	 *
	 * @return bool
	 */
	public static function eigener_schluessel(): bool {
		return '' !== self::konstante();
	}

	/**
	 * Schlüsseltext aus wp-config.php (neue, sonst frühere Konstante).
	 *
	 * @return string Leer, wenn keine gesetzt ist.
	 */
	private static function konstante(): string {
		foreach ( array( self::KONSTANTE, self::KONSTANTE_ALT ) as $name ) {
			if ( defined( $name ) && '' !== (string) constant( $name ) ) {
				return (string) constant( $name );
			}
		}
		return '';
	}

	/**
	 * Schlüssel (32 Bytes).
	 *
	 * @return string
	 */
	private static function schluessel(): string {
		$quelle = self::eigener_schluessel() ? self::konstante() : wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		// Bewusst der alte Name (Azure-Sync 1.x): Ein anderer Text würde übernommene Mails und das SMTP-Passwort unlesbar
		// machen.
		return hash_hmac( 'sha256', 'hbaes-azuresync-tresor', $quelle, true );
	}

	/**
	 * Verschlüsselt einen Text (vorher komprimiert).
	 *
	 * @param string $klartext Text.
	 * @return string Gespeichertes Format, leer wenn nicht verschlüsselt werden kann.
	 */
	public static function verschluesseln( string $klartext ): string {
		if ( ! self::verfuegbar() ) {
			return '';
		}
		$iv      = random_bytes( 12 );
		$tag     = '';
		$daten   = (string) gzcompress( $klartext, 6 );
		$chiffre = openssl_encrypt( $daten, self::VERFAHREN, self::schluessel(), OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $chiffre ) {
			return '';
		}
		return self::PRAEFIX . base64_encode( $iv . $tag . $chiffre ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binärdaten speichern.
	}

	/**
	 * Ob ein Text das gespeicherte Format hat (auch wenn der Schlüssel nicht mehr passt).
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function ist_verschluesselt( string $text ): bool {
		return 1 === preg_match( '#^' . self::PRAEFIX . '[A-Za-z0-9+/]{38,}={0,2}$#', $text );
	}

	/**
	 * Entschlüsselt einen gespeicherten Text.
	 *
	 * @param string $gespeichert Format aus verschluesseln().
	 * @return string|null Klartext, null wenn nicht lesbar (falscher Schlüssel, verändert, anderes Format).
	 */
	public static function entschluesseln( string $gespeichert ): ?string {
		if ( ! self::verfuegbar() || ! str_starts_with( $gespeichert, self::PRAEFIX ) ) {
			return null;
		}
		$roh = base64_decode( substr( $gespeichert, strlen( self::PRAEFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binärdaten lesen.
		if ( false === $roh || strlen( $roh ) < 29 ) {
			return null;
		}
		$daten = openssl_decrypt( substr( $roh, 28 ), self::VERFAHREN, self::schluessel(), OPENSSL_RAW_DATA, substr( $roh, 0, 12 ), substr( $roh, 12, 16 ) );
		if ( false === $daten ) {
			return null;
		}
		$klartext = @gzuncompress( $daten ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Kaputte Daten liefern false.
		return false === $klartext ? null : $klartext;
	}
}
