<?php
/** Records the Data Machine scheduler arguments without queuing a job. */

namespace DataMachine\Engine\Tasks;

class TaskScheduler {
	public static array $calls = array();

	/** Mirror the Data Machine scheduler signature, including the parent job ID slot. */
	public static function schedule( string $taskType, array $params = array(), array $context = array(), int $parentJobId = 0, ?string $operationKey = null ): int|false { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Dependency signature.
		self::$calls[] = compact( 'taskType', 'params', 'context', 'parentJobId', 'operationKey' );
		return 5000 + count( self::$calls );
	}
}
