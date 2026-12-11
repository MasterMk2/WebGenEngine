<?php
/**
 * What an export keeps in its temporary folder, sealed (docs/design/classic-theme-import.md §1.4.7, the
 * review's second and third rounds): a server that serves the folder's files as they are (one that runs
 * no PHP there) gives nothing of them in the clear, and a file changed on disk is refused.
 *
 * A file is its first line (WGE_Exporter_Job::GUARD), then records: the sealed bytes' length (4 bytes),
 * a nonce (24) and up to 64 KiB sealed with XChaCha20-Poly1305 (PHP's sodium, or WordPress's
 * sodium_compat when PHP has none). Each record is bound (its additional data) to the job and the file's
 * name, to the write it belongs to (the first record's nonce, new for each write: records of another
 * write of the same name do not fit), to its place (its number from 0) and to whether it is the last.
 * A file is whole only when its last record says so: records swapped, doubled, cut away at a record's
 * end, or every record cut away from an empty file, are refused, as libsodium's secretstream does.
 * Another request adds records after the first's (a ".part" file): each request ends its own records
 * with a last one, and a last record may be followed by more in such a file only, so a ".part" cut at
 * the end of an earlier request's records is not seen. Nor is a whole older version of a file put back
 * in its place (it is a whole write of its own): seeing that would need each file's write kept in the
 * database at every write. The key is the job's, in the list of jobs (the database), never in the folder.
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
	 * What a record is bound to: the file (job and name), its write, its number, whether it is the last.
	 *
	 * @param string $file  The job and the file's name.
	 * @param string $write The write's id (its first record's nonce).
	 * @param int    $index The record's number, from 0.
	 * @param bool   $last  Whether it is the write's last record.
	 * @return string
	 */
	public static function bound( $file, $write, $index, $last ) {
		return $file . "\0" . $write . pack( 'N', $index ) . ( $last ? "\1" : "\0" );
	}

	/**
	 * A record: the sealed bytes' length, the nonce, the sealed bytes.
	 *
	 * @param string $bytes What to seal (RECORD bytes at most).
	 * @param string $ad    What it is bound to.
	 * @param string $key   The key.
	 * @param string $nonce Its nonce (new for every record).
	 * @return string
	 */
	public static function seal( $bytes, $ad, $key, $nonce ) {
		if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
			$box = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $bytes, $ad, $nonce, $key );
		} else {
			$box = ParagonIE_Sodium_Compat::crypto_aead_xchacha20poly1305_ietf_encrypt( $bytes, $ad, $nonce, $key );
		}
		return pack( 'N', strlen( $box ) ) . $nonce . $box;
	}

	/**
	 * A record's bytes, or false when they are not what was sealed (changed, another key, file, write,
	 * place or end).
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

	/**
	 * Of a file opened to read, past its first line: its write's id and how many records it has (their
	 * heads only are read); array( '', 0 ) for none; false when the records are not whole.
	 *
	 * @param resource $file The file.
	 * @return array|false
	 */
	public static function count( $file ) {
		$write = '';
		$count = 0;
		while ( true ) {
			$head = fread( $file, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $head || '' === $head ) {
				return array( $write, $count );
			}
			$length = 4 === strlen( $head ) ? unpack( 'N', $head )[1] : 0;
			$nonce  = fread( $file, self::NONCE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( $length < self::TAG || $length > self::RECORD + self::TAG || ! is_string( $nonce ) || self::NONCE !== strlen( $nonce ) || 0 !== fseek( $file, $length, SEEK_CUR ) ) {
				return false;
			}
			$write = 0 === $count ? $nonce : $write;
			++$count;
		}
	}
}

/**
 * A file of the job being written: what is written goes out a record at a time; closing writes the last.
 */
class WGE_Exporter_Sealed_Writer {

	/** @var resource The file. */
	private $file;
	/** @var string The job and the file's name. */
	private $ad;
	/** @var string The key. */
	private $key;
	/** @var string The write's id ('' until the first record). */
	private $write;
	/** @var int The next record's number. */
	private $index;
	/** @var string What is not sealed yet. */
	private $buffer = '';
	/** @var string The last bytes written. */
	private $tail = '';
	/** @var bool Whether every record was written. */
	private $ok = true;

	/**
	 * A writer.
	 *
	 * @param resource $file  The file, open to write (at its end).
	 * @param string   $ad    The job and the file's name.
	 * @param string   $key   The key.
	 * @param string   $write The write's id of the records already there ('' for a new file).
	 * @param int      $index How many records are already there.
	 */
	public function __construct( $file, $ad, $key, $write = '', $index = 0 ) {
		$this->file  = $file;
		$this->ad    = $ad;
		$this->key   = $key;
		$this->write = $write;
		$this->index = $index;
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
		// A full record is written only once more follows it: the last record is written on close.
		if ( strlen( $this->buffer ) > WGE_Exporter_Sealed::RECORD ) {
			$at = 0;
			while ( strlen( $this->buffer ) - $at > WGE_Exporter_Sealed::RECORD ) {
				$this->put( substr( $this->buffer, $at, WGE_Exporter_Sealed::RECORD ), false );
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
	 * Seals and writes what is left as the last record (empty, for an empty file), and closes the file:
	 * whether everything was written.
	 *
	 * @return bool
	 */
	public function close() {
		$this->put( $this->buffer, true );
		$this->buffer = '';
		$closed       = fclose( $this->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $closed && $this->ok;
	}

	/**
	 * Writes a record.
	 *
	 * @param string $bytes The record's bytes.
	 * @param bool   $last  Whether it is the last.
	 */
	private function put( $bytes, $last ) {
		$nonce = random_bytes( WGE_Exporter_Sealed::NONCE );
		if ( '' === $this->write ) {
			$this->write = $nonce;
		}
		$record = WGE_Exporter_Sealed::seal( $bytes, WGE_Exporter_Sealed::bound( $this->ad, $this->write, $this->index, $last ), $this->key, $nonce );
		++$this->index;
		if ( fwrite( $this->file, $record ) !== strlen( $record ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$this->ok = false;
		}
	}
}

/**
 * A file of the job being read, past its first line: a record at a time, each opened and checked (its
 * place, its write, and that the file ends with a last record).
 */
class WGE_Exporter_Sealed_Reader {

	/** @var resource The file. */
	private $file;
	/** @var string The job and the file's name. */
	private $ad;
	/** @var string The key. */
	private $key;
	/** @var bool Whether a last record may be followed by more (a file added to by several requests). */
	private $added;
	/** @var string The write's id ('' until the first record). */
	private $write = '';
	/** @var int The next record's number. */
	private $index = 0;
	/** @var bool Whether the record read last was a last one. */
	private $last = false;
	/** @var string What is opened and not read yet. */
	private $plain = '';
	/** @var bool Whether the file's end is reached. */
	private $done = false;
	/** @var bool Whether a record was not what was sealed, or the file is not whole. */
	private $failed = false;

	/**
	 * A reader.
	 *
	 * @param resource $file  The file, past its first line.
	 * @param string   $ad    The job and the file's name.
	 * @param string   $key   The key.
	 * @param bool     $added Whether the file is added to by several requests.
	 */
	public function __construct( $file, $ad, $key, $added = false ) {
		$this->file  = $file;
		$this->ad    = $ad;
		$this->key   = $key;
		$this->added = $added;
	}

	/**
	 * Up to $max bytes: '' at the end, false when the file is not what was written.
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
	 * The next line, with its "\n": false at the end, or when the file is not what was written.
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
	 * The rest of the file, or false when it is not what was written.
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
	 * Whether everything is read (or the file is not what was written).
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
	 * Whether the file is not what was written: a record changed, out of its place, of another write,
	 * file or key, cut in its middle, or the file not ended by a last record.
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
			// A whole file ends with a last record (an empty file too: its one record is empty).
			$this->failed = ! $this->last;
			return false;
		}
		if ( $this->last && ! $this->added ) {
			$this->failed = true;
			return false;
		}
		$length = 4 === strlen( $head ) ? unpack( 'N', $head )[1] : 0;
		if ( $length < WGE_Exporter_Sealed::TAG || $length > WGE_Exporter_Sealed::RECORD + WGE_Exporter_Sealed::TAG ) {
			$this->failed = true;
			return false;
		}
		$nonce = $this->take( WGE_Exporter_Sealed::NONCE );
		$box   = $this->take( $length );
		if ( WGE_Exporter_Sealed::NONCE !== strlen( $nonce ) || strlen( $box ) !== $length ) {
			$this->failed = true;
			return false;
		}
		$write = '' === $this->write ? $nonce : $this->write;
		$bytes = false;
		foreach ( array( false, true ) as $last ) {
			$bytes = WGE_Exporter_Sealed::open( $box, WGE_Exporter_Sealed::bound( $this->ad, $write, $this->index, $last ), $nonce, $this->key );
			if ( false !== $bytes ) {
				$this->last = $last;
				break;
			}
		}
		if ( false === $bytes ) {
			$this->failed = true;
			return false;
		}
		$this->write  = $write;
		$this->plain .= $bytes;
		++$this->index;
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
