<?php
/**
 * Translation Hub admin screen (backward-compatible entry point).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Admin\Hub\HubController;

defined( 'ABSPATH' ) || exit;

/**
 * Thin subclass of {@see HubController} so existing references to
 * `TranslationHubPage` and its constants keep working (issue #722).
 */
class TranslationHubPage extends HubController {

	const PAGE_SLUG = HubController::PAGE_SLUG;

	const PER_PAGE = HubController::PER_PAGE;

	const PER_PAGE_OPTION = HubController::PER_PAGE_OPTION;

	const EXPORT_VAR = HubController::EXPORT_VAR;

	const CSV_EXPORT_LIMIT = HubController::CSV_EXPORT_LIMIT;

	const SELECTION_FIELD = HubController::SELECTION_FIELD;

	const BULK_CREATE_FIELD = HubController::BULK_CREATE_FIELD;

	const BULK_STATUS_VAR = HubController::BULK_STATUS_VAR;
}
