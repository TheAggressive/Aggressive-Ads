/**
 * A repository's floor declarations in miniature, shared by the tests of the
 * gate that compares them and the script that moves them.
 */

const digest = ( seed ) => `sha256:${ seed.repeat( 64 ).slice( 0, 64 ) }`;

export function floorFiles( {
	wp = '7.1',
	php = '8.4',
	testedWp = wp,
	imageWp = wp,
	library = `${ wp }.5`,
	ciPhp = php,
	phpstanId = '80400',
} = {} ) {
	return {
		'aggressive-ads.php': `<?php\n/**\n * Requires at least: ${ wp }\n * Requires PHP:      ${ php }\n */\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'tests/php/bootstrap-unit.php': `<?php\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'tests/php/phpstan-bootstrap.php': `<?php\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'phpcs.xml.dist': `<ruleset>\n\t<config name="testVersion" value="${ php }-"/>\n\t<config name="minimum_supported_wp_version" value="${ wp }"/>\n</ruleset>\n`,
		'README.md': `| PHP       | ${ php }+                                 |\n| WordPress | ${ wp }+                                 |\n`,
		'bin/local/wp-core.sh': `WP_VERSION="\${AGGR_TESTS_WP_VERSION:-${ testedWp }}"\n`,
		'compose.yml': `      args:\n        WORDPRESS_IMAGE: \${AGGR_WORDPRESS_IMAGE:-wordpress:${ imageWp }-php${ php }-apache@${ digest(
			'a'
		) }}\n        WP_CLI_IMAGE: \${AGGR_WP_CLI_IMAGE:-wordpress:cli-2.12.0-php${ php }@${ digest(
			'b'
		) }}\n`,
		'tests/docker/WordPress.Dockerfile': `ARG WORDPRESS_IMAGE=wordpress:${ imageWp }-php${ php }-apache@${ digest(
			'a'
		) }\n`,
		'bin/ci/php-forward.sh': `\t\texport AGGR_WORDPRESS_IMAGE='wordpress:${ imageWp }-php8.5-apache@${ digest(
			'c'
		) }'\n`,
		'tests/wp/composer.json': `{\n\t"require-dev": {\n\t\t"phpunit/phpunit": "^9.6",\n\t\t"wp-phpunit/wp-phpunit": "${ library }"\n\t}\n}\n`,
		'composer.json': JSON.stringify( {
			require: { php: `>=${ php }` },
			config: { platform: { php: `${ php }.1` } },
		} ),
		'phpstan.neon': `parameters:\n\tphpVersion: ${ phpstanId }\n`,
		'.github/workflows/ci.yml': `env:\n  NODE_VERSION: '24.18.1'\n  PHP_VERSION: '${ ciPhp }'\n`,
	};
}
