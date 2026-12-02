<?php
/**
 * SEO Analyzer Interface for Action Plan Engine.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract for pluggable SEO analyzers.
 */
interface SEO_Web_Analyzer_Interface {

	/**
	 * Unique machine identifier for this analyzer rule.
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Human-readable label for UI filters and badges.
	 *
	 * @return string
	 */
	public function get_label();

	/**
	 * Analyze combined GSC + GA4 context and return normalized actionable tasks.
	 *
	 * @param array $analytics_context Combined analytics payload.
	 * @return array[]
	 */
	public function analyze( array $analytics_context );
}
