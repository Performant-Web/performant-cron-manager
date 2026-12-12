import { spawnSync } from 'node:child_process';

// WP-CLI on the site under test: through wp-env's tests-cli container, or directly when the
// tests run inside the site's own container (bin/check sets PERFCRON_WP_ROOT), as debug-log.ts does.
export type WpCliResult = { status: number; stdout: string; stderr: string };

export function wpCli( args: string[] ): WpCliResult {
	const root = process.env.PERFCRON_WP_ROOT;
	const result = root
		? spawnSync( 'wp', args, { cwd: root, encoding: 'utf8' } )
		: spawnSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
	return { status: result.status ?? -1, stdout: result.stdout, stderr: result.stderr };
}
