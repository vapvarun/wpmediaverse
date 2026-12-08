<?php
/**
 * A renamed hook keeps its old name working, with a deprecation notice only for code that uses it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Integrations\Companions\CompanionRegistry;
use WP_UnitTestCase;

/**
 * The four wpmediaverse_ hooks became mvs_ in 2.8.0. The new name always fires; the old name fires through
 * apply_filters_deprecated() only when something listens to it, so a site that never used it sees no notice.
 *
 * @covers \WPMediaVerse\Integrations\Companions\CompanionRegistry::all
 */
class RenamedHookAliasTest extends WP_UnitTestCase {

	public function test_new_name_filters_without_a_notice(): void {
		$add = static fn( array $c ): array => $c + array( 'acme' => array( 'label' => 'Acme' ) );
		add_filter( 'mvs_companions', $add );
		$all = CompanionRegistry::all();
		remove_filter( 'mvs_companions', $add );

		$this->assertArrayHasKey( 'acme', $all );
	}

	public function test_old_name_still_filters_and_is_deprecated(): void {
		$this->setExpectedDeprecated( 'wpmediaverse_companions' );
		$add = static fn( array $c ): array => $c + array( 'legacy' => array( 'label' => 'Legacy' ) );
		add_filter( 'wpmediaverse_companions', $add );
		$all = CompanionRegistry::all();
		remove_filter( 'wpmediaverse_companions', $add );

		$this->assertArrayHasKey( 'legacy', $all );
		$this->assertArrayHasKey( 'buddynext', $all, 'The old-name listener receives the full catalog.' );
	}
}
