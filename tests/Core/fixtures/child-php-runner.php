<?php
/**
 * Runs a harness script in a child PHP process and returns its JSON output.
 *
 * The core classes (activator, bootstrap, deactivator, REST route resolver,
 * client-IP resolver) call WordPress functions that other suites already
 * stub — as no-ops, or with a fixed answer — in whichever test file loaded
 * first. A fresh process is the only way to load the REAL class next to
 * stubs that record what it does.
 *
 * @package StoreDash\Tests
 */

trait SD_Runs_Child_Php {

	/**
	 * Run a harness file and decode what it prints.
	 *
	 * @param string $harness Absolute path of the harness script.
	 * @param array  $config  Passed to the harness as one JSON argument.
	 * @return array Decoded JSON the harness printed.
	 */
	protected function run_child_php( string $harness, array $config = array() ): array {
		$process = proc_open(
			array( PHP_BINARY, $harness, (string) json_encode( $config ) ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process, 'could not start the child PHP process' );

		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		$this->assertSame( 0, $exit_code, "child process failed:\n$stdout\n$stderr" );

		$result = json_decode( (string) $stdout, true );
		$this->assertIsArray( $result, "child process printed no JSON:\n$stdout\n$stderr" );

		return $result;
	}
}
