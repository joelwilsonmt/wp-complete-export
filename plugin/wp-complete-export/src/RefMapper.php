<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * What to do with each reference the Rewriter finds.
 * The Collector (export) records them; the Resolver (import) translates them.
 */
interface RefMapper {
	/**
	 * @param string $type attachment|post|term|user.
	 * @param bool   $soft True when the reference was inferred from a key name, not a known definition.
	 * @return int|null New ID, 0 to clear the reference, null to leave it untouched.
	 */
	public function id( string $type, int $id, bool $soft ): ?int;

	/** @return string|null Replacement URL for a file in the source uploads folder, or null to leave it. */
	public function upload( string $rel_path ): ?string;

	/**
	 * A link into the source site.
	 *
	 * @param string $rest     What follows the site address: starts with "/", "?" or "#", or is empty.
	 * @param bool   $relative The link had no host, so leaving it alone would point at the new site.
	 * @return string|null Replacement URL, or null to leave it.
	 */
	public function link( string $rest, bool $relative = false ): ?string;
}
