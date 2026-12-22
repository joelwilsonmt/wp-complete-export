<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * Field knowledge gathered on the source site and shipped in the package, so the
 * receiving site can interpret meta without the source's field plugins active.
 */
final class Context {
	/** @var array<string,string> ACF field key => field type. */
	public array $acf;
	/** @var array<string,array<string,mixed>> post|term => meta key (wildcards allowed) => rule. */
	public array $rules;
	/** @var callable|null Looks up an unknown ACF field key on the source site. */
	private $acf_lookup;

	public function __construct( array $data = array(), ?callable $acf_lookup = null ) {
		$this->acf        = (array) ( $data['acf'] ?? array() );
		$this->rules      = (array) ( $data['rules'] ?? array() );
		$this->acf_lookup = $acf_lookup;
	}

	public function acf_type( string $key ): string {
		if ( $this->acf_lookup ) {
			// Asked every time: the export also notes which post types use the field.
			$this->acf[ $key ] = (string) call_user_func( $this->acf_lookup, $key );
		}
		return (string) ( $this->acf[ $key ] ?? '' );
	}

	/**
	 * @param string $object post|term|comment, optionally with a type: "post:shop_coupon".
	 * @return string|array|null
	 */
	public function rule( string $object, string $key ) {
		$base = strtok( $object, ':' );
		if ( $base !== $object ) {
			$rule = $this->find( $object, $key );
			if ( null !== $rule ) {
				return $rule;
			}
		}
		return $this->find( $base, $key );
	}

	/** @return string|array|null */
	private function find( string $object, string $key ) {
		$rules = (array) ( $this->rules[ $object ] ?? array() );
		if ( isset( $rules[ $key ] ) ) {
			return $rules[ $key ];
		}
		foreach ( $rules as $pattern => $rule ) {
			if ( false !== strpos( (string) $pattern, '*' ) && fnmatch( (string) $pattern, $key ) ) {
				return $rule;
			}
		}
		return null;
	}

	public function to_array(): array {
		return array(
			'acf'   => $this->acf,
			'rules' => $this->rules,
		);
	}
}
