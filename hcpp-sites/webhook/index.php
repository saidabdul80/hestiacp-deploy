<?php
/**
 * HestiaCP Sites plugin: quick-deploy webhook (installed to /usr/local/hestia/web/sites-webhook/).
 *
 *   POST https://<server>:<panel port>/sites-webhook/?u=<user>&d=<domain>&t=<token>
 *
 * Point a GitHub / GitLab / Bitbucket push webhook here. The token is checked by the plugin
 * (as root, against the site's stored token); pushes to other branches are ignored. A push that
 * arrives during a deployment is queued behind it (several such pushes share one queued deployment).
 */
header( 'Content-Type: text/plain; charset=utf-8' );
header( 'Cache-Control: no-store' );

$u = (string) ( $_GET['u'] ?? '' );
$d = strtolower( (string) ( $_GET['d'] ?? '' ) );
$t = (string) ( $_GET['t'] ?? '' );
if ( $_SERVER['REQUEST_METHOD'] !== 'POST'
	|| ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $u )
	|| ! preg_match( '/^[a-z0-9.-]{1,253}$/', $d )
	|| ! preg_match( '/^[a-f0-9]{40}$/', $t ) ) {
	http_response_code( 400 );
	echo "Bad request.\n";
	exit;
}

// Branch of the push: GitHub/Gitea/GitLab send "ref", Bitbucket sends push.changes[].new.name.
$ref = '';
$body = file_get_contents( 'php://input', false, null, 0, 5 * 1024 * 1024 );
$ctype = strtolower( (string) ( $_SERVER['CONTENT_TYPE'] ?? '' ) );
if ( strpos( $ctype, 'application/x-www-form-urlencoded' ) !== false && isset( $_POST['payload'] ) ) {
	$body = (string) $_POST['payload'];
}
$json = json_decode( (string) $body, true );
if ( is_array( $json ) ) {
	if ( isset( $json['ref'] ) && is_string( $json['ref'] ) ) {
		$ref = $json['ref'];
	} elseif ( isset( $json['push']['changes'][0]['new']['name'] ) && is_string( $json['push']['changes'][0]['new']['name'] ) ) {
		$ref = 'refs/heads/' . $json['push']['changes'][0]['new']['name'];
	}
}
if ( isset( $_SERVER['HTTP_X_GITHUB_EVENT'] ) && $_SERVER['HTTP_X_GITHUB_EVENT'] === 'ping' ) {
	echo "pong\n";
	exit;
}
if ( strlen( $ref ) > 255 || preg_match( '/[^A-Za-z0-9._\/+-]/', $ref ) ) $ref = 'invalid';

$cmd = '/usr/bin/sudo /usr/local/hestia/bin/v-invoke-plugin sites_webhook '
	. escapeshellarg( $u ) . ' ' . escapeshellarg( $d ) . ' ' . escapeshellarg( $t ) . ' ' . escapeshellarg( $ref );
$out = (string) shell_exec( $cmd . ' 2>/dev/null' );
$pos = strrpos( $out, '@@HCPP_SITES@@' );
$res = $pos === false ? null : json_decode( trim( substr( $out, $pos + 14 ) ), true );
if ( ! is_array( $res ) ) {
	http_response_code( 500 );
	echo "The Sites plugin did not respond.\n";
} elseif ( ! $res['ok'] ) {
	// Same answer for a wrong token, unknown site or disabled quick deploy.
	http_response_code( 403 );
	echo "Forbidden.\n";
} elseif ( isset( $res['data']['skipped'] ) ) {
	echo $res['data']['skipped'] . "\n";
} else {
	http_response_code( 202 );
	$id = (int) $res['data']['id'];
	if ( ! empty( $res['data']['existing'] ) ) {
		echo "Deployment #$id is already waiting; it deploys the latest commit when it starts.\n";
	} elseif ( ! empty( $res['data']['behind'] ) ) {
		echo "Deployment #$id queued; it starts when the current deployment finishes.\n";
	} else {
		echo "Deployment #$id queued.\n";
	}
}
