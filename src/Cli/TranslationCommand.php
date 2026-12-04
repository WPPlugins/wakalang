<?php
/**
 * `wp wakalang translation` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Application\SourceLanguageBackfillService;
use WakaLang\Application\TranslationDraftService;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;
use WakaLang\Translation\TranslationResolver;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Links, unlinks, lists, drafts and resolves translations from the command line.
 *
 * Thin wrappers over the same services as the REST controllers and the abilities
 * (DRY across every surface): {@see TranslationRepository}, the shared
 * {@see TranslationDraftService} and {@see TranslationResolver}.
 */
class TranslationCommand {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Shared draft-creation logic.
	 *
	 * @var TranslationDraftService
	 */
	private $drafts;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Source-language backfill service (issue #725).
	 *
	 * @var SourceLanguageBackfillService
	 */
	private $backfill;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository              $translations Translation links repository.
	 * @param TranslationResolver                $resolver     Translation target resolver.
	 * @param TranslationDraftService            $drafts       Shared draft-creation logic.
	 * @param LanguageRepository                 $languages    Language registry.
	 * @param SourceLanguageBackfillService|null $backfill     Source-language backfill service (defaults to one built over $translations/$languages).
	 */
	public function __construct(
		TranslationRepository $translations,
		TranslationResolver $resolver,
		TranslationDraftService $drafts,
		LanguageRepository $languages,
		?SourceLanguageBackfillService $backfill = null
	) {
		$this->translations = $translations;
		$this->resolver     = $resolver;
		$this->drafts       = $drafts;
		$this->languages    = $languages;
		$this->backfill     = $backfill instanceof SourceLanguageBackfillService ? $backfill : new SourceLanguageBackfillService( $translations, $languages );
	}

	/**
	 * Link an object into a translation group for a language.
	 *
	 * ## OPTIONS
	 *
	 * --object_id=<id>
	 * : The object (post) id to link.
	 *
	 * --language_code=<code>
	 * : The language this object represents.
	 *
	 * [--object_type=<type>]
	 * : Object type. Default `post`.
	 *
	 * [--group_id=<uuid>]
	 * : Join this existing translation group instead of creating a new one.
	 *
	 * [--source_language_code=<code>]
	 * : The language this object was translated from.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function link( $args, $assoc_args ) {
		unset( $args );

		$object_type = isset( $assoc_args['object_type'] ) ? sanitize_key( (string) $assoc_args['object_type'] ) : 'post';
		$object_id   = isset( $assoc_args['object_id'] ) ? (int) $assoc_args['object_id'] : 0;
		$language    = isset( $assoc_args['language_code'] ) ? sanitize_key( (string) $assoc_args['language_code'] ) : '';
		$group_id    = isset( $assoc_args['group_id'] ) && '' !== $assoc_args['group_id'] ? (string) $assoc_args['group_id'] : null;
		$source      = isset( $assoc_args['source_language_code'] ) && '' !== $assoc_args['source_language_code']
			? sanitize_key( (string) $assoc_args['source_language_code'] )
			: null;

		$this->require_edit_post( $object_id );

		if ( ! $this->languages->is_valid_code( $language ) ) {
			/* translators: %s: language code. */
			WP_CLI::error( sprintf( __( 'Unknown language "%s".', 'wakalang' ), $language ) );
		}

		$group = $this->translations->link( $object_type, $object_id, $language, $group_id, $object_type, $source );
		if ( null === $group ) {
			WP_CLI::error( __( 'Could not link the object (the language slot may already be taken).', 'wakalang' ) );
		}

		/* translators: 1: object type, 2: object ID, 3: language code, 4: translation group ID. */
		WP_CLI::success( sprintf( __( 'Linked %1$s #%2$d as "%3$s" in group %4$s.', 'wakalang' ), $object_type, $object_id, $language, $group ) );
	}

	/**
	 * Remove an object from its translation group.
	 *
	 * ## OPTIONS
	 *
	 * --object_id=<id>
	 * : The object (post) id to unlink.
	 *
	 * [--object_type=<type>]
	 * : Object type. Default `post`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function unlink( $args, $assoc_args ) {
		unset( $args );

		$object_type = isset( $assoc_args['object_type'] ) ? sanitize_key( (string) $assoc_args['object_type'] ) : 'post';
		$object_id   = isset( $assoc_args['object_id'] ) ? (int) $assoc_args['object_id'] : 0;

		$this->require_edit_post( $object_id );

		if ( ! $this->translations->unlink( $object_type, $object_id ) ) {
			/* translators: 1: object type, 2: object ID. */
			WP_CLI::warning( sprintf( __( '%1$s #%2$d was not linked.', 'wakalang' ), $object_type, $object_id ) );
			return;
		}

		/* translators: 1: object type, 2: object ID. */
		WP_CLI::success( sprintf( __( 'Unlinked %1$s #%2$d.', 'wakalang' ), $object_type, $object_id ) );
	}

	/**
	 * List every language version in an object's translation group.
	 *
	 * ## OPTIONS
	 *
	 * --object_id=<id>
	 * : The object (post) id whose group to list.
	 *
	 * [--object_type=<type>]
	 * : Object type. Default `post`.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function list_group( $args, $assoc_args ) {
		unset( $args );

		$object_type = isset( $assoc_args['object_type'] ) ? sanitize_key( (string) $assoc_args['object_type'] ) : 'post';
		$object_id   = isset( $assoc_args['object_id'] ) ? (int) $assoc_args['object_id'] : 0;
		$format      = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$this->require_edit_post( $object_id );

		$link = $this->translations->find_for_object( $object_type, $object_id );
		if ( null === $link ) {
			CliOutput::rows( $format, array() );
			return;
		}

		$rows = array();
		foreach ( $this->translations->translations_in_group( $link->group_id() ) as $member ) {
			$rows[] = array(
				'language'    => $member->language_code(),
				'object_type' => $member->object_type(),
				'object_id'   => $member->object_id(),
				'source'      => (string) $member->source_language_code(),
			);
		}

		CliOutput::rows( $format, $rows );
	}

	/**
	 * Create a draft translation of a post for a target language.
	 *
	 * ## OPTIONS
	 *
	 * --source_post_id=<id>
	 * : The post to translate from.
	 *
	 * --target_language=<code>
	 * : The language to create the draft in.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function create_draft( $args, $assoc_args ) {
		unset( $args );

		$source = isset( $assoc_args['source_post_id'] ) ? (int) $assoc_args['source_post_id'] : 0;
		$target = isset( $assoc_args['target_language'] ) ? sanitize_key( (string) $assoc_args['target_language'] ) : '';

		$this->require_edit_post( $source );

		$result = $this->drafts->create_draft( $source, $target );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		/* translators: 1: draft post ID, 2: target language code, 3: source post ID. */
		WP_CLI::success( sprintf( __( 'Created draft post #%1$d (%2$s) from post #%3$d.', 'wakalang' ), (int) $result, $target, $source ) );
	}

	/**
	 * Resolve an object's translation in a target language.
	 *
	 * ## OPTIONS
	 *
	 * --object_id=<id>
	 * : The source object (post) id.
	 *
	 * --target_language=<code>
	 * : The language to resolve to.
	 *
	 * [--object_type=<type>]
	 * : Object type. Default `post`.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function resolve( $args, $assoc_args ) {
		unset( $args );

		$object_type = isset( $assoc_args['object_type'] ) ? sanitize_key( (string) $assoc_args['object_type'] ) : 'post';
		$object_id   = isset( $assoc_args['object_id'] ) ? (int) $assoc_args['object_id'] : 0;
		$target      = isset( $assoc_args['target_language'] ) ? sanitize_key( (string) $assoc_args['target_language'] ) : '';
		$format      = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$this->require_edit_post( $object_id );

		$resolved_id = $this->resolver->resolve_object_id( $object_type, $object_id, $target );

		CliOutput::map(
			$format,
			array(
				'found'     => null !== $resolved_id,
				'object_id' => null === $resolved_id ? 0 : (int) $resolved_id,
				'url'       => (string) $this->resolver->resolve_permalink( $object_type, $object_id, $target, false ),
			)
		);
	}

	/**
	 * Backfill `source_language_code` on existing links whose group has a
	 * determinable default-language member (issue #725). See
	 * {@see \WakaLang\Application\SourceLanguageBackfillService}.
	 *
	 * A whole-table maintenance operation like `wakalang content
	 * assign-default-language`, not scoped to one object, so it carries no
	 * `edit_post` gate of its own.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Maximum rows to update in this run. Re-run the command to continue a
	 * backlog larger than the limit (already-determined rows are skipped
	 * automatically). Default 1000.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function backfill_source( $args, $assoc_args ) {
		unset( $args );

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$limit  = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : SourceLanguageBackfillService::DEFAULT_LIMIT;

		$result = $this->backfill->backfill( $limit );

		CliOutput::map( $format, $result );

		WP_CLI::success(
			sprintf(
				/* translators: 1: rows updated, 2: rows that could not be determined, 3: rows left for a further run. */
				__( 'Backfilled %1$d row(s); %2$d could not be determined automatically.%3$s', 'wakalang' ),
				(int) $result['updated'],
				(int) $result['undeterminable'],
				(int) $result['remaining'] > 0
					? ' ' . sprintf(
						/* translators: %d: number of rows left for a further run. */
						__( '%d row(s) remaining — re-run to continue.', 'wakalang' ),
						(int) $result['remaining']
					)
					: ''
			)
		);
	}

	/**
	 * Gate a command on the same `edit_post` capability the post editor and the
	 * Abilities surface use (`Abilities\TranslationAbilities`), so the language
	 * allow-list ({@see \WakaLang\Permissions\TranslationPermissionService}) —
	 * enforced once via `map_meta_cap` — denies a restricted user here too.
	 *
	 * Skipped when WP-CLI has no impersonated user (`--user` not passed, the
	 * default for automation scripts): `current_user_can()` then resolves
	 * against user id 0, which holds no capabilities at all and would fail
	 * every invocation, breaking every existing script that relied on the
	 * prior no-capability-check behaviour. Passing `--user=<id>` opts a command
	 * into the same restriction a Translation Contributor/Editor gets
	 * everywhere else.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private function require_edit_post( $post_id ) {
		if ( ! get_current_user_id() ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', (int) $post_id ) ) {
			WP_CLI::error( __( 'You are not allowed to edit this object.', 'wakalang' ) );
		}
	}
}
