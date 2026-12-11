<?php
/**
 * What an export keeps in its temporary folder, sealed (docs/design/classic-theme-import.md §1.4.7, the
 * review's second round): a server that serves the folder's files as they are (one that runs no PHP
 * there) gives nothing of them in the clear.
 *
 * A file is its first line (WGE_Exporter_Job::GUARD), then records: the sealed bytes' length (4 bytes),
 * a nonce (24) and up to 64 KiB sealed with XChaCha20-Poly1305 (PHP's sodium, or WordPress's
 * sodium_compat when PHP has none), bound to the job and to the file's name. Another request adds
 * records after the first's. The key is the job's, in the list of jobs (the database), never in the
 * folder. Whoever can write in the folder can still cut a file at a record's end or swap two records of
 * one file; the manifest's sizes and SHA-256 (WGE checks them) see that in what is zipped.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sealing.
 */
class WGE_Exporter_Sealed {

	/** Bytes of a record before sealing, at most. */
	const RECORD = 65536;
	/** A nonce's bytes. */
	const NONCE = 24;
	/** A key's bytes. */
	const KEY = 32;
	/** What sealing adds to a record. */
	const TAG = 16;

	/**
	 * Whether files can be sealed here (PHP's sodium; else WordPress's sodium_compat, loaded if need be).
	 *
	 * @return bool
	 */
	public static function available() {
		if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) && function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' ) ) {
			return true;
		}
		if ( ! class_exists( 'ParagonIE_Sodium_Compat' ) && defined( 'WPINC' ) && is_readable( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
		}
		return class_exists( 'ParagonIE_Sodium_Compat' );
	}

	/**
	 * A new key.
	 *
	 * @return string
	 */
	public static function key() {
		return random_bytes( self::KEY );
	}

	/**
	 * A record: the sealed bytes' length, the nonce, the sealed bytes.
	 *
	 * @param string $bytes What to seal (RECORD bytes at most).
	 * @param string $ad    What it is bound to.
	 * @param string $key   The key.
	 * @return string
	 */
	public static function seal( $bytes, $ad, $key ) {
		$nonce = random_bytes( self::NONCE );
		if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
			$box = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $bytes, $ad, $nonce, $key );
		} else {
			$box = ParagonIE_Sodium_Compat::crypto_aead_xchacha20poly1305_ietf_encrypt( $bytes, $ad, $nonce, $key );
		}
		return pack( 'N', strlen( $box ) ) . $nonce . $box;
	}

	/**
	 * A record's bytes, or false when they are not what was sealed (changed, another key or name).
	 *
	 * @param string $box   The sealed bytes.
	 * @param string $ad    What it is bound to.
	 * @param string $nonce The nonce.
	 * @param string $key   The key.
	 * @return string|false
	 */
	public static function open( $box, $ad, $nonce, $key ) {
		try {
			if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' ) ) {
				$bytes = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $box, $ad, $nonce, $key );
			} else {
				$bytes = ParagonIE_Sodium_Compat::crypto_aead_xchacha20poly1305_ietf_decrypt( $box, $ad, $nonce, $key );
			}
		} catch ( Throwable $e ) {
			return false;
		}
		return is_string( $bytes ) ? $bytes : false;
	}
}

/**
 * A file of the job being written: what is written goes out a record at a time.
 */
class WGE_Exporter_Sealed_Writer {

	/** @var resource The file. */
	private $file;
	/** @var string What the records are bound to. */
	private $ad;
	/** @var string The key. */
	private $key;
	/** @var string What is not sealed yet. */
	private $buffer = '';
	/** @var string The last bytes written. */
	private $tail = '';
	/** @var bool Whether every record was written. */
	private $ok = true;

	/**
	 * A writer.
	 *
	 * @param resource $file The file, open to write.
	 * @param string   $ad   What the records are bound to.
	 * @param string   $key  The key.
	 */
	public function __construct( $file, $ad, $key ) {
		$this->file = $file;
		$this->ad   = $ad;
		$this->key  = $key;
	}

	/**
	 * Writes bytes.
	 *
	 * @param string $bytes The bytes.
	 * @return int
	 */
	public function write( $bytes ) {
		$bytes         = (string) $bytes;
		$this->buffer .= $bytes;
		$this->tail    = substr( $this->tail . substr( $bytes, -64 ), -64 );
		if ( strlen( $this->buffer ) >= WGE_Exporter_Sealed::RECORD ) {
			$at = 0;
			while ( strlen( $this->buffer ) - $at >= WGE_Exporter_Sealed::RECORD ) {
				$this->put( substr( $this->buffer, $at, WGE_Exporter_Sealed::RECORD ) );
				$at += WGE_Exporter_Sealed::RECORD;
			}
			$this->buffer = (string) substr( $this->buffer, $at );
		}
		return strlen( $bytes );
	}

	/**
	 * The last 64 bytes written (at most).
	 *
	 * @return string
	 */
	public function tail() {
		return $this->tail;
	}

	/**
	 * Seals and writes what is left, and closes the file: whether everything was written.
	 *
	 * @return bool
	 */
	public function close() {
		if ( '' !== $this->buffer ) {
			$this->put( $this->buffer );
			$this->buffer = '';
		}
		$closed = fclose( $this->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $closed && $this->ok;
	}

	/**
	 * Writes a record.
	 *
	 * @param string $bytes The record's bytes.
	 */
	private function put( $bytes ) {
		$record = WGE_Exporter_Sealed::seal( $bytes, $this->ad, $this->key );
		if ( fwrite( $this->file, $record ) !== strlen( $record ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$this->ok = false;
		}
	}
}

/**
 * A file of the job being read, past its first line: a record at a time, each opened and checked.
 */
class WGE_Exporter_Sealed_Reader {

	/** @var resource The file. */
	private $file;
	/** @var string What the records are bound to. */
	private $ad;
	/** @var string The key. */
	private $key;
	/** @var string What is opened and not read yet. */
	private $plain = '';
	/** @var bool Whether the file's end is reached. */
	private $done = false;
	/** @var bool Whether a record was not what was sealed. */
	private $failed = false;

	/**
	 * A reader.
	 *
	 * @param resource $file The file, past its first line.
	 * @param string   $ad   What the records are bound to.
	 * @param string   $key  The key.
	 */
	public function __construct( $file, $ad, $key ) {
		$this->file = $file;
		$this->ad   = $ad;
		$this->key  = $key;
	}

	/**
	 * Up to $max bytes: '' at the end, false when a record is not what was sealed.
	 *
	 * @param int $max How many bytes at most.
	 * @return string|false
	 */
	public function read( $max ) {
		while ( strlen( $this->plain ) < $max && $this->next() ) {
			continue;
		}
		if ( $this->failed ) {
			return false;
		}
		$out         = (string) substr( $this->plain, 0, $max );
		$this->plain = (string) substr( $this->plain, strlen( $out ) );
		return $out;
	}

	/**
	 * The next line, with its "\n": false at the end, or when a record is not what was sealed.
	 *
	 * @return string|false
	 */
	public function line() {
		while ( false === strpos( $this->plain, "\n" ) && $this->next() ) {
			continue;
		}
		if ( $this->failed || '' === $this->plain ) {
			return false;
		}
		$at          = strpos( $this->plain, "\n" );
		$length      = false === $at ? strlen( $this->plain ) : $at + 1;
		$out         = (string) substr( $this->plain, 0, $length );
		$this->plain = (string) substr( $this->plain, $length );
		return $out;
	}

	/**
	 * The rest of the file, or false when a record is not what was sealed.
	 *
	 * @return string|false
	 */
	public function rest() {
		while ( $this->next() ) {
			continue;
		}
		if ( $this->failed ) {
			return false;
		}
		$out         = $this->plain;
		$this->plain = '';
		return $out;
	}

	/**
	 * Whether everything is read (or a record was not what was sealed).
	 *
	 * @return bool
	 */
	public function eof() {
		if ( '' !== $this->plain ) {
			return false;
		}
		return ! $this->next();
	}

	/**
	 * Whether a record was not what was sealed (changed on disk, cut in the middle, another key or name).
	 *
	 * @return bool
	 */
	public function failed() {
		return $this->failed;
	}

	/** Closes the file. */
	public function close() {
		fclose( $this->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Opens the next record: whether there was one.
	 *
	 * @return bool
	 */
	private function next() {
		if ( $this->done || $this->failed ) {
			return false;
		}
		$head = $this->take( 4 );
		if ( '' === $head ) {
			$this->done = true;
			return false;
		}
		$length = 4 === strlen( $head ) ? unpack( 'N', $head )[1] : 0;
		if ( $length < WGE_Exporter_Sealed::TAG || $length > WGE_Exporter_Sealed::RECORD + WGE_Exporter_Sealed::TAG ) {
			$this->failed = true;
			return false;
		}
		$nonce = $this->take( WGE_Exporter_Sealed::NONCE );
		$box   = $this->take( $length );
		$bytes = strlen( $nonce ) === WGE_Exporter_Sealed::NONCE && strlen( $box ) === $length ? WGE_Exporter_Sealed::open( $box, $this->ad, $nonce, $this->key ) : false;
		if ( false === $bytes ) {
			$this->failed = true;
			return false;
		}
		$this->plain .= $bytes;
		return true;
	}

	/**
	 * Up to $count bytes of the file (fewer only at its end).
	 *
	 * @param int $count How many.
	 * @return string
	 */
	private function take( $count ) {
		$out = '';
		while ( strlen( $out ) < $count && ! feof( $this->file ) ) {
			$chunk = fread( $this->file, $count - strlen( $out ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$out .= $chunk;
		}
		return $out;
	}
}
