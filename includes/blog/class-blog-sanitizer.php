<?php
/**
 * Deterministic Gutenberg Post-Processor & Quality Sanitizer.
 *
 * Runs after LLM assembly and before wp_kses_post() / publishing to enforce
 * ASCII hyphens, eco-compliance, cliche cleanup, Title Case anchors, numeric
 * scannability, clean table markup, and trailing punctuation.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic sanitizer for generated Gutenberg post_content.
 */
class SEO_Web_Blog_Sanitizer {

	/**
	 * Run all deterministic sanitization passes on Gutenberg post_content.
	 *
	 * @param string $content Raw assembled Gutenberg post_content.
	 * @return string
	 */
	public static function sanitize( $content ) {
		$content = (string) $content;
		if ( '' === trim( $content ) ) {
			return '';
		}

		// Protect Gutenberg block comments (<!-- wp:... -->) and HTML tag attributes (href/src/alt) during text-node passes.
		$tokens   = array();
		$idx      = 0;
		$protected = (string) preg_replace_callback(
			'#(<!--\s*/?wp:[^>]*-->|<[a-zA-Z0-9]+(?:\s+[^>]*?)?>)#s',
			function ( $m ) use ( &$tokens, &$idx ) {
				$key            = '[[[SW_PROTECTED_' . $idx . ']]]';
				$tokens[ $key ] = $m[0];
				++$idx;
				return $key;
			},
			$content
		);

		$protected = self::normalize_dashes( $protected );
		$protected = self::clean_cliches_and_eco_violations( $protected );
		$protected = self::normalize_spelled_out_digits( $protected );

		$restored = ! empty( $tokens ) ? strtr( $protected, $tokens ) : $protected;
		$restored = self::enforce_anchor_title_case( $restored );
		$restored = self::strip_table_figcaptions( $restored );
		$restored = self::ensure_final_paragraph_punctuation( $restored );

		return $restored;
	}

	/**
	 * Convert em-dashes and en-dashes in text nodes to standard ASCII hyphens.
	 *
	 * @param string $text Protected text content.
	 * @return string
	 */
	private static function normalize_dashes( $text ) {
		return str_replace( array( "\xE2\x80\x94", "\xE2\x80\x93" ), '-', (string) $text );
	}

	/**
	 * Rewrite leaked AI cliches, Vietnamese scientific mislabels, and anti-eco marine advice.
	 *
	 * @param string $text Protected text content.
	 * @return string
	 */
	private static function clean_cliches_and_eco_violations( $text ) {
		$patterns = array(
			'/\bMany travelers wonder how\s+([^.?!]+)\./i' => 'The story behind how $1 is rooted in local history.',
			'/\bMany travelers wonder\b/i'                  => 'Visitors often ask',
			'/\bseasoned travelers\b/i'                    => 'experienced visitors',
			'/\bscientifically known as\b/i'               => 'locally known in Vietnamese as',
			'/\bpristine tropical gem\b/i'                 => 'quiet coastal island',
			'/\bslice of paradise\b/i'                     => 'scenic coastal stop',
			'/\bunforgettable glimpse\b/i'                 => 'practical look',
			'/\bnestled within\b/i'                       => 'located within',
			'/\bfish feeding\b/i'                          => 'eco-friendly snorkeling',
			'/\bfeed(?:ing)?\s+(?:the\s+)?fish\b/i'        => 'observing reef fish without feeding them',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), (string) $text );
	}

	/**
	 * Normalize common spelled-out durations and measurements to scannable digits.
	 *
	 * @param string $text Protected text content.
	 * @return string
	 */
	private static function normalize_spelled_out_digits( $text ) {
		$word_to_num = array(
			'five'        => '5',
			'ten'         => '10',
			'fifteen'     => '15',
			'twenty'      => '20',
			'twenty-five' => '25',
			'thirty'      => '30',
			'forty'       => '40',
			'forty-five'  => '45',
			'fifty'       => '50',
			'sixty'       => '60',
		);

		$num_alt = implode( '|', array_keys( $word_to_num ) );
		$unit    = '(minutes?|mins?|hours?|hrs?|meters?|m|kilometers?|km)';

		// Convert "twenty to twenty-five minutes" -> "20-25 minutes".
		$text = (string) preg_replace_callback(
			'/\b(' . $num_alt . ')\s+to\s+(' . $num_alt . ')\s+' . $unit . '\b/i',
			function ( $m ) use ( $word_to_num ) {
				$a = $word_to_num[ strtolower( $m[1] ) ] ?? $m[1];
				$b = $word_to_num[ strtolower( $m[2] ) ] ?? $m[2];
				return $a . '-' . $b . ' ' . strtolower( $m[3] );
			},
			(string) $text
		);

		// Convert "ten meters" -> "10 meters".
		$text = (string) preg_replace_callback(
			'/\b(' . $num_alt . ')\s+' . $unit . '\b/i',
			function ( $m ) use ( $word_to_num ) {
				$a = $word_to_num[ strtolower( $m[1] ) ] ?? $m[1];
				return $a . ' ' . strtolower( $m[2] );
			},
			$text
		);

		return $text;
	}

	/**
	 * Convert all-lowercase anchor texts to Title Case.
	 *
	 * @param string $content HTML content.
	 * @return string
	 */
	private static function enforce_anchor_title_case( $content ) {
		return (string) preg_replace_callback(
			'#(<a\b[^>]*>)(.*?)(</a>)#is',
			function ( $m ) {
				$inner = (string) $m[2];
				$plain = trim( wp_strip_all_tags( $inner ) );
				if ( '' !== $plain && $plain === $inner && mb_strtolower( $plain, 'UTF-8' ) === $plain ) {
					$inner = mb_convert_case( $plain, MB_CASE_TITLE, 'UTF-8' );
				}
				return $m[1] . $inner . $m[3];
			},
			(string) $content
		);
	}

	/**
	 * Strip <figcaption class="wp-element-caption">...</figcaption> inside wp:table blocks.
	 *
	 * @param string $content HTML content.
	 * @return string
	 */
	private static function strip_table_figcaptions( $content ) {
		return (string) preg_replace_callback(
			'#<!--\s*wp:table\b[^>]*-->.*?<!--\s*/wp:table\s*-->#is',
			function ( $m ) {
				return (string) preg_replace( '#<figcaption\b[^>]*>.*?</figcaption>#is', '', $m[0] );
			},
			(string) $content
		);
	}

	/**
	 * Ensure the final paragraph block ends with proper punctuation (., !, or ?).
	 *
	 * @param string $content Gutenberg post_content.
	 * @return string
	 */
	private static function ensure_final_paragraph_punctuation( $content ) {
		return (string) preg_replace_callback(
			'#(<p\b[^>]*>)(.*?)(</p>\s*<!--\s*/wp:paragraph\s*-->\s*)$#is',
			function ( $m ) {
				$inner   = rtrim( (string) $m[2] );
				$plain   = rtrim( wp_strip_all_tags( $inner ) );
				if ( '' !== $plain && 1 !== preg_match( '/[.!?]$/u', $plain ) ) {
					$inner .= '.';
				}
				return $m[1] . $inner . $m[3];
			},
			(string) $content
		);
	}
}
