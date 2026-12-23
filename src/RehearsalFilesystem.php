<?php
/**
 * The WordPress filesystem a rehearsed call gets: it reads, and records what it would change.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Stands in for WP_Filesystem during a rehearsal. Every method that changes a
 * file reports it to the recorder and answers false, so nothing is written.
 * Reading works as usual.
 *
 * Load the WordPress filesystem classes before this one.
 */
class RehearsalFilesystem extends \WP_Filesystem_Direct {

	/**
	 * Name core uses for this class: WP_Filesystem_{METHOD}.
	 */
	public const METHOD = 'AxleAgentApprovalsRehearsal';

	/**
	 * Told about every change that was refused: action and path.
	 *
	 * @var callable|null
	 */
	public static $recorder = null;

	/**
	 * Records a refused change.
	 *
	 * @param string $action What was tried.
	 * @param string $path   File or folder.
	 * @return bool Always false.
	 */
	private function refuse( string $action, $path ): bool {
		if ( self::$recorder ) {
			call_user_func( self::$recorder, $action, (string) $path );
		}

		return false;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment, Generic.CodeAnalysis.UnusedFunctionParameter -- Signatures of WP_Filesystem_Direct.
	public function put_contents( $file, $contents, $mode = false ) {
		return $this->refuse( 'write', $file );
	}

	public function copy( $source, $destination, $overwrite = false, $mode = false ) {
		return $this->refuse( 'write', $destination );
	}

	public function move( $source, $destination, $overwrite = false ) {
		return $this->refuse( 'move', $source );
	}

	public function delete( $file, $recursive = false, $type = false ) {
		return $this->refuse( 'delete', $file );
	}

	public function mkdir( $path, $chmod = false, $chown = false, $chgrp = false ) {
		return $this->refuse( 'folder', $path );
	}

	public function rmdir( $path, $recursive = false ) {
		return $this->refuse( 'delete', $path );
	}

	public function touch( $file, $time = 0, $atime = 0 ) {
		return $this->refuse( 'write', $file );
	}

	public function chmod( $file, $mode = false, $recursive = false ) {
		return $this->refuse( 'permissions', $file );
	}

	public function chown( $file, $owner, $recursive = false ) {
		return $this->refuse( 'permissions', $file );
	}

	public function chgrp( $file, $group, $recursive = false ) {
		return $this->refuse( 'permissions', $file );
	}
	// phpcs:enable
}
