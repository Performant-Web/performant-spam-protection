<?php
/**
 * The parts of Fluent Forms that Integrations\FluentForms uses, for PHPStan (checked against 7.0.1).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

namespace FluentForm\App\Models {
	class Form {
		/**
		 * @param mixed $id
		 * @return object|null
		 */
		public static function find( $id ) {}
	}
}

namespace FluentForm\App\Helpers {
	class Helper {
		/**
		 * @param int $formId
		 * @return array<int, string>
		 */
		public static function getWhiteListedFields( $formId ) {}
	}
}

namespace FluentForm\App\Services\Form {
	class SubmissionHandlerService {
		/**
		 * @param array<mixed> $formDataRaw
		 * @param int          $formId
		 * @return array<mixed>
		 */
		public function handleSubmission( $formDataRaw, $formId ) {}
	}
}

namespace FluentForm\Framework\Validator {
	class ValidationException extends \Exception {}
}
