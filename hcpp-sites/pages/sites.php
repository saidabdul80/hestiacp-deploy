<?php
/**
 * Sites page: Forge-style management of the logged-in Hestia user's web domains.
 * Rendered inside the Hestia UI by Pluginable at /list/web/?p=sites.
 */

$pu = ( isset( $_SESSION['look'] ) && $_SESSION['look'] !== '' ) ? $_SESSION['look'] : ( $_SESSION['user'] ?? '' );
if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $pu ) || ! class_exists( 'HcppSites' ) ) {
	echo '<div class="container"><p>Invalid user.</p></div>';
	return;
}

$h = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
$self = '/list/web/?p=sites';
$types = HcppSites::types();
$runtimes = HcppSites::runtime_labels();

/** Call the root side of the plugin; returns [ok, data|error]. */
$invoke = function ( $action, ...$extra ) use ( $pu ) {
	$cmd = '/usr/bin/sudo /usr/local/hestia/bin/v-invoke-plugin ' . escapeshellarg( $action ) . ' ' . escapeshellarg( $pu );
	foreach ( $extra as $e ) $cmd .= ' ' . escapeshellarg( (string) $e );
	$out = (string) shell_exec( $cmd . ' 2>/dev/null' );
	$pos = strrpos( $out, '@@HCPP_SITES@@' );
	if ( $pos === false ) return [ false, 'The Sites plugin did not respond.' ];
	$res = json_decode( trim( substr( $out, $pos + strlen( '@@HCPP_SITES@@' ) ) ), true );
	if ( ! is_array( $res ) ) return [ false, 'The Sites plugin returned an invalid response.' ];
	return $res['ok'] ? [ true, $res['data'] ] : [ false, $res['error'] ];
};
$payload = function ( $arr ) { return base64_encode( json_encode( $arr ) ); };

$flash = function ( $type, $msg, $extra = null ) {
	$_SESSION['hcpp_sites_flash'] = [ 'type' => $type, 'msg' => $msg, 'extra' => $extra ];
};
$redirect = function ( $query = '' ) use ( $self ) {
	header( 'Location: ' . $self . $query );
	exit();
};
$q = function ( $params ) { return '&' . http_build_query( $params ); };

/* ---------------------------------------------------------------------- */
/* Handle form posts                                                       */
/* ---------------------------------------------------------------------- */

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['hcpp_action'] ) ) {
	if ( empty( $_POST['token'] ) || empty( $_SESSION['token'] ) || ! hash_equals( (string) $_SESSION['token'], (string) $_POST['token'] ) ) {
		$flash( 'error', 'Your session expired. Please try again.' );
		$redirect();
	}
	$act = (string) $_POST['hcpp_action'];
	$domain = (string) ( $_POST['domain'] ?? '' );
	$back = $q( [ 'view' => 'site', 'domain' => $domain ] );

	if ( $act === 'create' ) {
		$in = [
			'domain'    => (string) ( $_POST['existing'] ?? '' ) !== '' ? (string) $_POST['existing'] : (string) ( $_POST['new_domain'] ?? '' ),
			'ip'        => (string) ( $_POST['ip'] ?? '' ),
			'type'      => (string) ( $_POST['type'] ?? '' ),
			'runtime'   => (string) ( $_POST['runtime'] ?? '' ),
			'repo'      => (string) ( $_POST['repo'] ?? '' ),
			'branch'    => (string) ( $_POST['branch'] ?? '' ),
			'web_dir'   => (string) ( $_POST['web_dir'] ?? '' ),
			'php'       => (string) ( $_POST['php'] ?? 'default' ),
			'node'      => (string) ( $_POST['node'] ?? '' ),
			'start_cmd' => (string) ( $_POST['start_cmd'] ?? '' ),
			'db'        => [
				'create'   => ! empty( $_POST['create_db'] ),
				'type'     => (string) ( $_POST['db_type'] ?? '' ),
				'name'     => (string) ( $_POST['db_name'] ?? '' ),
				'user'     => (string) ( $_POST['db_user'] ?? '' ),
				'password' => (string) ( $_POST['db_password'] ?? '' ),
				'write'    => ! empty( $_POST['db_write'] ),
			],
			'prepare_env' => ! empty( $_POST['prepare_env'] ),
			'ssl'       => ! empty( $_POST['ssl'] ),
			'deploy'    => ! empty( $_POST['deploy'] ),
		];
		if ( $in['type'] === 'wordpress' && trim( $in['repo'] ) === '' ) $in['db']['create'] = false;
		[ $ok, $res ] = $invoke( 'sites_create', $payload( $in ) );
		if ( ! $ok ) {
			$_SESSION['hcpp_sites_form'] = $_POST;
			$flash( 'error', $res );
			$redirect( '&view=new' );
		}
		$extra = [ 'notes' => $res['notes'], 'db' => $res['db'] ];
		$d = $res['domain'];
		if ( $in['type'] === 'wordpress' && trim( $in['repo'] ) === '' ) {
			// A fresh WordPress: Hestia's own installer downloads it and creates the database and admin user.
			$flash( 'ok', "Site $d created. Finish with Hestia's WordPress installer below." );
			header( 'Location: /add/webapp/?' . http_build_query( [ 'app' => 'WordPress', 'domain' => $d ] ) );
			exit();
		}
		if ( ! empty( $res['deploy']['id'] ) ) {
			$flash( 'ok', ( $res['created_domain'] ? "Site $d created." : "$d is now managed by Sites." ) . ' The deployment is running.', $extra );
			$redirect( $q( [ 'view' => 'deploy', 'domain' => $d, 'id' => $res['deploy']['id'] ] ) );
		}
		$flash( 'ok', $res['created_domain'] ? "Site $d created." : "$d is now managed by Sites.", $extra );
		$redirect( $q( [ 'view' => 'site', 'domain' => $d ] ) );
	}

	if ( $act === 'update' ) {
		$in = [
			'type'         => (string) ( $_POST['type'] ?? '' ),
			'runtime'      => (string) ( $_POST['runtime'] ?? '' ),
			'repo'         => (string) ( $_POST['repo'] ?? '' ),
			'branch'       => (string) ( $_POST['branch'] ?? '' ),
			'web_dir'      => (string) ( $_POST['web_dir'] ?? '' ),
			'php'          => (string) ( $_POST['php'] ?? 'default' ),
			'node'         => (string) ( $_POST['node'] ?? '' ),
			'start_cmd'    => (string) ( $_POST['start_cmd'] ?? '' ),
			'reload_fpm'   => ! empty( $_POST['reload_fpm'] ),
			'zero_downtime' => ! empty( $_POST['zero_downtime'] ),
			'releases_keep' => (string) ( $_POST['releases_keep'] ?? '1' ),
			'shared_paths' => (string) ( $_POST['shared_paths'] ?? '' ),
		];
		[ $ok, $res ] = $invoke( 'sites_update', $domain, $payload( $in ) );
		if ( ! $ok ) {
			$_SESSION['hcpp_sites_form'] = $_POST;
			$flash( 'error', $res );
			$redirect( $q( [ 'view' => 'settings', 'domain' => $domain ] ) );
		}
		$flash( 'ok', 'Settings saved.', [ 'notes' => $res['notes'] ] );
		$redirect( $back );
	}

	if ( $act === 'save_script' ) {
		$op = (string) ( $_POST['op'] ?? 'save' );
		$in = [ 'script' => (string) ( $_POST['script'] ?? '' ), 'reset' => $op === 'reset', 'deploy' => $op === 'deploy' ];
		[ $ok, $res ] = $invoke( 'sites_script', $domain, $payload( $in ) );
		if ( $ok && ! empty( $res['deploy']['id'] ) ) $redirect( $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $res['deploy']['id'] ] ) );
		if ( ! $ok ) $_SESSION['hcpp_sites_script'] = $in['script'];
		$flash( $ok ? 'ok' : 'error', $ok ? ( $op === 'reset' ? 'Deploy script reset to the default for this project type.' : 'Deploy script saved.' ) : $res );
		$redirect( $back . '#deploy-script' );
	}

	if ( $act === 'deploy' ) {
		[ $ok, $res ] = $invoke( 'sites_deploy', $domain );
		if ( $ok && ( ! empty( $res['behind'] ) || ! empty( $res['existing'] ) ) ) {
			$flash( 'ok', ! empty( $res['existing'] ) ? 'A deployment is already waiting: it deploys the latest commit when it starts.' : 'Queued: it starts when the current deployment finishes.' );
		}
		if ( $ok ) $redirect( $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $res['id'] ] ) );
		$flash( 'error', $res );
		$redirect( ( $_POST['from'] ?? '' ) === 'list' ? '' : $back );
	}

	if ( $act === 'switch_branch' ) {
		$branch = (string) ( $_POST['branch'] ?? '' );
		$dep = ! empty( $_POST['deploy'] );
		[ $ok, $res ] = $invoke( 'sites_switch_branch', $domain, $branch, $dep ? '1' : '' );
		if ( $ok && $dep && ! empty( $res['id'] ) ) $redirect( $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $res['id'] ] ) );
		$flash( $ok ? 'ok' : 'error', $ok ? "Branch set to $branch. It is checked out on the next deployment." : $res );
		$redirect( $back );
	}

	if ( $act === 'quick_deploy' ) {
		[ $ok, $site ] = $invoke( 'sites_get', $domain );
		if ( $ok ) {
			$in = [ 'type' => $site['type'], 'runtime' => $site['runtime'], 'web_dir' => $site['web_dir'], 'start_cmd' => $site['start_cmd'], 'quick_deploy' => ( $_POST['op'] ?? '' ) === 'on' ];
			[ $ok, $res ] = $invoke( 'sites_update', $domain, $payload( $in ) );
		} else {
			$res = $site;
		}
		$flash( $ok ? 'ok' : 'error', $ok ? ( ( $_POST['op'] ?? '' ) === 'on' ? 'Quick deploy enabled: add the webhook URL to your repository.' : 'Quick deploy disabled.' ) : $res );
		$redirect( $back );
	}

	if ( $act === 'activate' ) {
		$rel = (string) ( $_POST['release'] ?? '' );
		[ $ok, $res ] = $invoke( 'sites_activate', $domain, $rel );
		$flash( $ok ? 'ok' : 'error', $ok ? "Release $rel is live again." : $res, $ok ? [ 'notes' => $res['notes'] ] : null );
		$redirect( $back . '#releases' );
	}

	if ( $act === 'regen_token' ) {
		[ $ok, $res ] = $invoke( 'sites_token', $domain );
		$flash( $ok ? 'ok' : 'error', $ok ? 'New webhook URL created. Update it in your repository: the old one no longer works.' : $res );
		$redirect( $back );
	}

	if ( $act === 'env_save' ) {
		[ $ok, $res ] = $invoke( 'sites_env_save', $domain, $payload( [ 'content' => (string) ( $_POST['content'] ?? '' ), 'restart' => ! empty( $_POST['restart'] ) ] ) );
		$flash( $ok ? 'ok' : 'error', $ok ? '.env saved.' . ( ! empty( $_POST['restart'] ) ? ' The app was restarted.' : '' ) : $res );
		$redirect( $q( [ 'view' => 'env', 'domain' => $domain ] ) );
	}

	if ( $act === 'app_ctl' ) {
		$op = (string) ( $_POST['op'] ?? '' );
		[ $ok, $res ] = $invoke( 'sites_app_ctl', $domain, $op );
		$done = [ 'start' => 'started', 'stop' => 'stopped', 'restart' => 'restarted' ][ $op ] ?? 'updated';
		$flash( $ok ? 'ok' : 'error', $ok ? "Node app $done." : $res );
		$redirect( $back );
	}

	if ( $act === 'remove' ) {
		[ $ok, $res ] = $invoke( 'sites_remove', $domain );
		$flash( $ok ? 'ok' : 'error', $ok ? "$domain is no longer managed by Sites. Its files and web domain were kept." : $res );
		$redirect( $ok ? '' : $back );
	}

	if ( $act === 'deploy_key' ) {
		[ $ok, $res ] = $invoke( 'sites_deploy_key', '1' );
		$flash( $ok ? 'ok' : 'error', $ok ? 'SSH key created.' : $res );
		$redirect( '&view=new' );
	}

	$redirect();
}

/* ---------------------------------------------------------------------- */
/* Shared bits                                                             */
/* ---------------------------------------------------------------------- */

$view = (string) ( $_GET['view'] ?? '' );
$domain = strtolower( (string) ( $_GET['domain'] ?? '' ) );
$msg = $_SESSION['hcpp_sites_flash'] ?? null;
unset( $_SESSION['hcpp_sites_flash'] );
$token = $h( $_SESSION['token'] ?? '' );

$show_flash = function () use ( $msg, $h ) {
	if ( ! $msg ) return;
	$cls = $msg['type'] === 'ok' ? 'alert-success' : 'alert-danger';
	$icon = $msg['type'] === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation';
	echo '<div class="alert ' . $cls . ' u-mb20" role="alert"><i class="fas ' . $icon . '"></i><p>' . $h( $msg['msg'] ) . '</p></div>';
	foreach ( $msg['extra']['notes'] ?? [] as $n ) {
		echo '<div class="alert alert-info u-mb10" role="alert"><i class="fas fa-circle-info"></i><p>' . $h( $n ) . '</p></div>';
	}
	if ( ! empty( $msg['extra']['db'] ) ) {
		$db = $msg['extra']['db'];
		echo '<div class="alert alert-info u-mb20" role="alert"><i class="fas fa-database"></i><p>Database <b>' . $h( $db['database'] ) . '</b> created. Save the password now, it is not shown again:<br>'
			. 'Host: ' . $h( $db['host'] ) . ':' . (int) $db['port'] . '<br>Database: ' . $h( $db['database'] ) . '<br>User: ' . $h( $db['username'] ) . '<br>Password: <code>' . $h( $db['password'] ) . '</code>'
			. ( ! empty( $db['target'] ) ? '<br>The first deployment writes these settings to ' . $h( $db['target'] ) . '.' : '' ) . '</p></div>';
	}
};

$post_button = function ( $fields, $icon, $title, $confirm = '', $label = false ) use ( $self, $token, $h ) {
	$html = '<form method="post" action="' . $h( $self ) . '" style="display:inline"';
	if ( $confirm !== '' ) $html .= ' onsubmit="return confirm(' . $h( json_encode( $confirm ) ) . ')"';
	$html .= '><input type="hidden" name="token" value="' . $token . '">';
	foreach ( $fields as $k => $v ) $html .= '<input type="hidden" name="' . $h( $k ) . '" value="' . $h( $v ) . '">';
	if ( $label ) {
		$html .= '<button type="submit" class="button button-secondary"><i class="fas ' . $h( $icon ) . '"></i>' . $h( $title ) . '</button></form>';
	} else {
		$html .= '<button type="submit" class="units-table-row-action-link" title="' . $h( $title ) . '" style="background:none;border:0;cursor:pointer;padding:0 6px;">';
		$html .= '<i class="fas ' . $h( $icon ) . '"></i><span class="u-hide-desktop">' . $h( $title ) . '</span></button></form>';
	}
	return $html;
};

$status_badge = function ( $d ) use ( $h ) {
	if ( ! $d ) return '<span class="u-text-gray" style="opacity:.7">Never deployed</span>';
	$map = [
		'success' => [ 'fa-circle-check', 'icon-green', 'Deployed' ],
		'failed'  => [ 'fa-circle-xmark', 'icon-red', 'Failed' ],
		'running' => [ 'fa-spinner fa-spin', 'icon-blue', 'Deploying' ],
		'queued'  => [ 'fa-hourglass-half', 'icon-orange', 'Queued' ],
	];
	[ $i, $c, $l ] = $map[ $d['status'] ] ?? [ 'fa-circle-question', 'icon-gray', $d['status'] ];
	return '<i class="fas ' . $i . ' ' . $c . ' u-mr5"></i>' . $h( $l );
};

$app_badge = function ( $app ) use ( $h ) {
	if ( ! $app ) return '';
	$s = $app['state'];
	$c = $s === 'RUNNING' ? 'icon-green' : ( in_array( $s, [ 'FATAL', 'BACKOFF', 'EXITED' ], true ) ? 'icon-red' : 'icon-gray' );
	return '<i class="fas fa-circle ' . $c . ' u-mr5" style="font-size:.7em"></i>Node ' . $h( strtolower( $s ) );
};

$ago = function ( $ts ) {
	if ( ! $ts ) return '';
	$s = time() - strtotime( $ts );
	if ( $s < 60 ) return 'just now';
	if ( $s < 3600 ) return floor( $s / 60 ) . ' min ago';
	if ( $s < 86400 ) return floor( $s / 3600 ) . ' h ago';
	return floor( $s / 86400 ) . ' d ago';
};

$duration = function ( $d ) {
	if ( empty( $d['started'] ) ) return '';
	$end = ! empty( $d['finished'] ) ? strtotime( $d['finished'] ) : time();
	$s = max( 0, $end - strtotime( $d['started'] ) );
	return $s >= 60 ? floor( $s / 60 ) . 'm ' . ( $s % 60 ) . 's' : $s . 's';
};

$repo_label = function ( $repo ) {
	if ( preg_match( '#(?:github\.com|gitlab\.com|bitbucket\.org)[:/](.+?)(?:\.git)?$#', $repo, $m ) ) return $m[1];
	return preg_replace( '#^https?://[^@/]+@#', 'https://', $repo );
};

$type_icon = function ( $type ) use ( $types, $h ) {
	$icon = $types[ $type ]['icon'] ?? 'fa-solid fa-cube';
	return '<i class="' . $h( $icon ) . ' u-mr5" style="width:1.1em;text-align:center"></i>';
};

$back_bar = function ( $href, $label, $right = '' ) use ( $h ) {
	echo '<div class="toolbar"><div class="toolbar-inner"><div class="toolbar-buttons">'
		. '<a class="button button-secondary button-back" href="' . $h( $href ) . '"><i class="fas fa-arrow-left icon-blue"></i>' . $h( $label ) . '</a>'
		. '</div><div class="toolbar-buttons">' . $right . '</div></div></div>';
};

$pre_style = 'overflow:auto;padding:12px;background:#111;color:#ddd;border-radius:4px;white-space:pre-wrap;word-break:break-all;font-size:.85em;line-height:1.45;';

/* Form fields used by both "New site" and "Settings". */
$site_fields = function ( $f, $is_new ) use ( $types, $runtimes, $h ) {
	$php_templates = $f['_php_templates'];
	$node_versions = $f['_node_versions'];
	?>
	<div class="u-mb10">
		<label for="type" class="form-label">Project type</label>
		<select class="form-select" name="type" id="type">
			<?php foreach ( $types as $k => $t ) { ?>
				<option value="<?= $h( $k ) ?>" <?= $k === $f['type'] ? 'selected' : '' ?>><?= $h( $t['label'] ) ?></option>
			<?php } ?>
		</select>
	</div>
	<div class="u-mb10 js-runtime-row">
		<label for="runtime" class="form-label">Runs as</label>
		<select class="form-select" name="runtime" id="runtime" data-current="<?= $h( $f['runtime'] ) ?>">
			<?php foreach ( $runtimes as $k => $l ) { ?>
				<option value="<?= $h( $k ) ?>" <?= $k === $f['runtime'] ? 'selected' : '' ?>><?= $h( $l ) ?></option>
			<?php } ?>
		</select>
		<p class="hint js-runtime-hint" style="margin-top:4px"></p>
	</div>
	<div class="u-mb10">
		<label for="repo" class="form-label">Git repository <span class="hint">(optional; SSH or HTTPS URL)</span></label>
		<input type="text" class="form-control" name="repo" id="repo" value="<?= $h( $f['repo'] ) ?>" placeholder="git@github.com:owner/repo.git" autocomplete="off" spellcheck="false">
	</div>
	<div class="u-mb10">
		<label for="branch" class="form-label">Branch</label>
		<input type="text" class="form-control" name="branch" id="branch" value="<?= $h( $f['branch'] ) ?>" placeholder="main" spellcheck="false">
	</div>
	<div class="u-mb10 js-webdir">
		<label for="web_dir" class="form-label">Web directory <span class="hint">(inside public_html; empty = public_html itself)</span></label>
		<input type="text" class="form-control" name="web_dir" id="web_dir" value="<?= $h( $f['web_dir'] ) ?>" spellcheck="false" data-touched="<?= $is_new ? '' : '1' ?>">
	</div>
	<div class="u-mb10 js-php">
		<label for="php" class="form-label">PHP version</label>
		<select class="form-select" name="php" id="php">
			<?php foreach ( $php_templates as $t ) {
				$label = $t === 'default' ? 'Default (' . PHP_MAJOR_VERSION . '.x server default)' : str_replace( [ 'PHP-', '_' ], [ 'PHP ', '.' ], $t ); ?>
				<option value="<?= $h( $t ) ?>" <?= $t === $f['php'] ? 'selected' : '' ?>><?= $h( $label ) ?></option>
			<?php } ?>
		</select>
	</div>
	<div class="u-mb10 js-node-ver">
		<label for="node" class="form-label">Node.js version <span class="hint">(used by the deploy script and the Node server)</span></label>
		<select class="form-select" name="node" id="node">
			<?php foreach ( $node_versions as $v ) { ?>
				<option value="<?= $h( $v ) ?>" <?= $v === $f['node'] ? 'selected' : '' ?>><?= $h( $v ) ?></option>
			<?php } ?>
			<option value="" <?= $f['node'] === '' ? 'selected' : '' ?>>System node (<?= $h( trim( (string) @shell_exec( 'node -v 2>/dev/null' ) ) ?: 'not installed' ) ?>)</option>
		</select>
	</div>
	<div class="u-mb10 js-node">
		<label for="start_cmd" class="form-label">Start command <span class="hint">(runs in public_html; PORT and HOST are set for you)</span></label>
		<input type="text" class="form-control" name="start_cmd" id="start_cmd" value="<?= $h( $f['start_cmd'] ) ?>" spellcheck="false" data-touched="<?= $is_new ? '' : '1' ?>">
	</div>
	<?php
};

$fields_script = function () use ( $types, $h ) {
	?>
	<script>
	(function () {
		var types = <?= json_encode( $types ) ?>;
		var hints = {
			php: 'Apache + PHP-FPM serve the web directory.',
			static: 'Files in the web directory are served as they are; no PHP.',
			node: 'Your app runs as a background process (restarted after every deployment) and nginx proxies the domain to it.'
		};
		var type = document.getElementById('type'), rt = document.getElementById('runtime');
		var webdir = document.getElementById('web_dir'), start = document.getElementById('start_cmd');
		function show(sel, on) { document.querySelectorAll(sel).forEach(function (e) { e.style.display = on ? '' : 'none'; }); }
		function sync(changedType) {
			var t = types[type.value];
			Array.prototype.forEach.call(rt.options, function (o) { o.hidden = t.runtimes.indexOf(o.value) < 0; o.disabled = o.hidden; });
			if (t.runtimes.indexOf(rt.value) < 0) rt.value = t.runtimes[0];
			show('.js-runtime-row', t.runtimes.length > 1);
			var r = rt.value;
			document.querySelector('.js-runtime-hint').textContent = hints[r];
			show('.js-webdir', r !== 'node');
			show('.js-php', r === 'php');
			show('.js-node', r === 'node');
			show('.js-node-ver', r !== 'php' || type.value === 'laravel' || type.value === 'symfony' || type.value === 'other');
			if (changedType && !webdir.getAttribute('data-touched')) webdir.value = (t.web_dir && t.web_dir[r] !== undefined) ? t.web_dir[r] : '';
			if (changedType && !start.getAttribute('data-touched')) start.value = t.start || 'npm run start';
		}
		webdir.addEventListener('input', function () { webdir.setAttribute('data-touched', '1'); });
		start.addEventListener('input', function () { start.setAttribute('data-touched', '1'); });
		type.addEventListener('change', function () { sync(true); });
		rt.addEventListener('change', function () { sync(true); });
		sync(false);
	})();
	</script>
	<?php
};

/* ---------------------------------------------------------------------- */
/* View: new site                                                          */
/* ---------------------------------------------------------------------- */

if ( $view === 'new' ) {
	[ $ok_list, $list ] = $invoke( 'sites_list' );
	$unmanaged = $ok_list ? $list['unmanaged'] : [];
	[ , $key ] = $invoke( 'sites_deploy_key', '' );
	$nodes = HcppSites::node_versions();
	$f = [ 'existing' => (string) ( $_GET['domain'] ?? '' ), 'new_domain' => '', 'type' => 'laravel', 'runtime' => 'php', 'repo' => '', 'branch' => 'main',
		'web_dir' => 'public', 'php' => 'default', 'node' => $nodes[0] ?? '', 'start_cmd' => 'npm run start', 'create_db' => '', 'db_type' => '', 'db_name' => '', 'db_user' => '', 'db_password' => HcppSites::random_password(),
		'db_write' => '1', 'prepare_env' => '1', 'ssl' => '', 'deploy' => '1', 'ip' => '' ];
	// The user's IPs, shown like Hestia's Add Web Domain: the public (NAT) address when there is one.
	$user_ips = [];
	exec( '/usr/bin/sudo /usr/local/hestia/bin/v-list-user-ips ' . escapeshellarg( $pu ) . ' json 2>/dev/null', $ip_out );
	foreach ( json_decode( implode( '', $ip_out ), true ) ?: [] as $ip => $v ) {
		$user_ips[ $ip ] = trim( (string) ( $v['NAT'] ?? '' ) ) !== '' ? trim( $v['NAT'] ) : $ip;
	}
	if ( $f['existing'] !== '' ) {
		// Adopting an existing domain: guess the web directory from its current document root.
		foreach ( $unmanaged as $u ) {
			if ( $u['domain'] === $f['existing'] && $u['docroot'] !== '' ) {
				$f['web_dir'] = trim( str_replace( "/home/$pu/web/{$u['domain']}/public_html", '', $u['docroot'] ), '/' );
			}
		}
	}
	if ( isset( $_SESSION['hcpp_sites_form'] ) ) {
		$f = array_merge( $f, array_intersect_key( $_SESSION['hcpp_sites_form'], $f ) );
		foreach ( [ 'deploy', 'db_write', 'prepare_env', 'create_db', 'ssl' ] as $cb ) $f[ $cb ] = empty( $_SESSION['hcpp_sites_form'][ $cb ] ) ? '' : '1';
		unset( $_SESSION['hcpp_sites_form'] );
	} elseif ( $f['existing'] !== '' ) {
		// An existing site: deploying it resets the checkout to the branch, so that is opt-in.
		$f['deploy'] = '';
	}
	// "Manage" on an existing domain: same form, but for adopting that domain rather than creating one.
	$adopt = null;
	foreach ( $unmanaged as $u ) {
		if ( $u['domain'] === $f['existing'] ) $adopt = $u;
	}
	$f['_php_templates'] = array_merge( [ 'default' ], array_map( function ( $p ) { return basename( $p, '.tpl' ); }, glob( '/usr/local/hestia/data/templates/web/php-fpm/PHP-*.tpl' ) ?: [] ) );
	$f['_node_versions'] = $nodes;
	$back_bar( $self, 'Sites', $adopt
		? '<button type="submit" class="button" form="main-form"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>'
		: '<button type="submit" class="button" form="main-form"><i class="fas fa-rocket icon-purple"></i>Create Site</button>' );
	?>
	<div class="container">
		<form id="main-form" method="post" action="<?= $h( $self ) ?>">
			<input type="hidden" name="token" value="<?= $token ?>">
			<input type="hidden" name="hcpp_action" value="create">
			<div class="form-container">
				<?php if ( $adopt ) { ?>
					<h1 class="u-mb10">Manage <?= $h( $adopt['domain'] ) ?></h1>
					<p class="hint u-mb20">Sites takes over this existing domain so you can deploy it, switch branches and edit its deploy script. Its files stay as they are<?= $adopt['git'] ? '; the repository and branch of its git checkout are filled in automatically when left empty' : '' ?>.</p>
				<?php } else { ?>
					<h1 class="u-mb20">New Site</h1>
				<?php } ?>
				<?php $show_flash(); ?>
				<?php if ( $adopt ) { ?>
					<input type="hidden" name="existing" id="existing" value="<?= $h( $adopt['domain'] ) ?>">
				<?php } else { ?>
				<div class="u-mb10">
					<label for="existing" class="form-label">Domain</label>
					<select class="form-select" name="existing" id="existing">
						<option value="">New domain…</option>
						<?php foreach ( $unmanaged as $u ) { ?>
							<option value="<?= $h( $u['domain'] ) ?>" <?= $u['domain'] === $f['existing'] ? 'selected' : '' ?>><?= $h( $u['domain'] ) ?> (existing<?= $u['git'] ? ', git checkout' : '' ?>)</option>
						<?php } ?>
					</select>
				</div>
				<?php } ?>
				<div class="u-mb10 js-new-domain">
					<label for="new_domain" class="form-label">New domain <span class="hint">(a Hestia web domain is created for it)</span></label>
					<input type="text" class="form-control" name="new_domain" id="new_domain" value="<?= $h( $f['new_domain'] ) ?>" placeholder="app.example.com" spellcheck="false">
				</div>
				<?php if ( ! $adopt ) { ?>
				<div class="u-mb10 js-new-domain">
					<label for="ip" class="form-label">IP Address</label>
					<select class="form-select" name="ip" id="ip">
						<?php foreach ( $user_ips as $ip => $label ) { ?>
							<option value="<?= $h( $ip ) ?>" <?= $ip === $f['ip'] ? 'selected' : '' ?>><?= $h( $label ) ?></option>
						<?php } ?>
					</select>
				</div>
				<?php } ?>
				<?php $site_fields( $f, true ); ?>
				<?php
				$db_systems = HcppSites::db_systems();
				$db_labels = [ 'mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL' ];
				$prepare_texts = [];
				$db_targets = [];
				foreach ( array_keys( $types ) as $tk ) { $prepare_texts[ $tk ] = HcppSites::env_prepare_text( $tk ); $db_targets[ $tk ] = HcppSites::db_target( $tk ); }
				?>
				<div class="form-check u-mb10 js-prepare">
					<input class="form-check-input" type="checkbox" name="prepare_env" id="prepare_env" value="1" <?= $f['prepare_env'] ? 'checked' : '' ?>>
					<label for="prepare_env">Prepare the environment on the first deployment<br><span class="hint js-prepare-text"></span><span class="hint"> (an existing .env is never changed)</span></label>
				</div>
				<?php if ( $db_systems ) { ?>
				<div class="js-db u-mb10" style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:12px 14px">
					<div class="form-check u-mb10">
						<input class="form-check-input" type="checkbox" name="create_db" id="create_db" value="1" <?= $f['create_db'] ? 'checked' : '' ?>>
						<label for="create_db"><b>Create a database</b> for this site</label>
					</div>
					<div class="js-db-fields">
						<?php if ( count( $db_systems ) > 1 ) { ?>
						<div class="u-mb10">
							<label for="db_type" class="form-label">Engine</label>
							<select class="form-select" name="db_type" id="db_type">
								<?php foreach ( $db_systems as $t ) { ?><option value="<?= $h( $t ) ?>" <?= $t === $f['db_type'] ? 'selected' : '' ?>><?= $h( $db_labels[ $t ] ) ?></option><?php } ?>
							</select>
						</div>
						<?php } else { ?>
							<input type="hidden" name="db_type" value="<?= $h( $db_systems[0] ) ?>">
							<p class="hint u-mb10">Engine: <?= $h( $db_labels[ $db_systems[0] ] ) ?></p>
						<?php } ?>
						<div class="u-mb10">
							<label for="db_name" class="form-label">Database name</label>
							<div style="display:flex;align-items:center;gap:4px"><span style="opacity:.7"><?= $h( $pu ) ?>_</span><input type="text" class="form-control" name="db_name" id="db_name" value="<?= $h( $f['db_name'] ) ?>" maxlength="<?= max( 1, 31 - strlen( $pu ) ) ?>" spellcheck="false"></div>
						</div>
						<div class="u-mb10">
							<label for="db_user" class="form-label">Database user</label>
							<div style="display:flex;align-items:center;gap:4px"><span style="opacity:.7"><?= $h( $pu ) ?>_</span><input type="text" class="form-control" name="db_user" id="db_user" value="<?= $h( $f['db_user'] ) ?>" maxlength="<?= max( 1, 31 - strlen( $pu ) ) ?>" spellcheck="false"></div>
						</div>
						<div class="u-mb10">
							<label for="db_password" class="form-label">Password</label>
							<div style="display:flex;gap:8px"><input type="text" class="form-control" name="db_password" id="db_password" value="<?= $h( $f['db_password'] ) ?>" spellcheck="false" autocomplete="off" style="font-family:monospace">
							<button type="button" class="button button-secondary" id="db_gen" title="Generate"><i class="fas fa-arrows-rotate"></i></button></div>
						</div>
						<div class="form-check">
							<input class="form-check-input" type="checkbox" name="db_write" id="db_write" value="1" <?= $f['db_write'] ? 'checked' : '' ?>>
							<label for="db_write">Write the connection settings on the first deployment<br><span class="hint js-db-target"></span></label>
						</div>
					</div>
				</div>
				<?php } ?>
				<div class="form-check u-mb10" <?= $adopt && $adopt['ssl'] ? 'style="display:none"' : '' ?>>
					<input class="form-check-input" type="checkbox" name="ssl" id="ssl" value="1" <?= $f['ssl'] && ! ( $adopt && $adopt['ssl'] ) ? 'checked' : '' ?>>
					<label for="ssl">Get a Let's Encrypt SSL certificate <span class="hint">(the domain must already point to this server)</span></label>
				</div>
				<div class="form-check u-mb20">
					<input class="form-check-input" type="checkbox" name="deploy" id="deploy" value="1" <?= $f['deploy'] ? 'checked' : '' ?>>
					<?php if ( $adopt ) { ?>
						<label for="deploy">Deploy after saving <span class="hint">(<?= $adopt['git'] ? 'fetches the branch, resets the checkout to it and runs the deploy script' : 'public_html must be empty to clone the repository' ?>)</span></label>
					<?php } else { ?>
						<label for="deploy">Deploy now <span class="hint">(clones the repository into public_html and runs the deploy script)</span></label>
					<?php } ?>
				</div>
				<p class="hint u-mb10 js-wp-hint">WordPress without a repository: after creating the site you are taken to Hestia's WordPress installer.</p>
				<div class="u-mb10">
					<label class="form-label">Deploy key <span class="hint">(for private repositories: add it as a read-only deploy key)</span></label>
					<?php if ( ! empty( $key['key'] ) ) { ?>
						<textarea class="form-control" rows="3" readonly onclick="this.select()" style="font-family:monospace;font-size:.85em"><?= $h( $key['key'] ) ?></textarea>
						<p class="hint">Your SSH public key (<?= $h( $key['file'] ) ?>). On GitHub: repository → Settings → Deploy keys → Add deploy key.</p>
					<?php } else { ?>
						<p class="hint">You have no SSH key yet. Create one (it stays in your home folder; only its public half is shown).</p>
					<?php } ?>
				</div>
			</div>
		</form>
		<?php if ( empty( $key['key'] ) ) { ?>
			<div class="form-container"><?= $post_button( [ 'hcpp_action' => 'deploy_key' ], 'fa-key icon-orange', 'Create SSH key', '', true ) ?></div>
		<?php } ?>
	</div>
	<?php $fields_script(); ?>
	<script>
	(function () {
		var ex = document.getElementById('existing'), type = document.getElementById('type'), repo = document.getElementById('repo');
		var nd = document.getElementById('new_domain'), rt = document.getElementById('runtime');
		var prepareTexts = <?= json_encode( $prepare_texts ) ?>, dbTargets = <?= json_encode( $db_targets ) ?>, types = <?= json_encode( $types ) ?>;
		var cdb = document.getElementById('create_db'), dbn = document.getElementById('db_name'), dbu = document.getElementById('db_user');
		var maxLen = <?= max( 1, 31 - strlen( $pu ) ) ?>;
		function suggest() {
			var d = (ex.value || nd.value || '').toLowerCase().replace(/^https?:\/\//, '');
			var n = d.split('.')[0].replace(/[^a-z0-9]/g, '').substring(0, maxLen) || 'app';
			if (dbn && !dbn.getAttribute('data-touched')) dbn.value = n;
			if (dbu && !dbu.getAttribute('data-touched')) dbu.value = n;
		}
		function sync() {
			var wpFresh = type.value === 'wordpress' && !repo.value.trim();
			document.querySelectorAll('.js-new-domain').forEach(function (el) { el.style.display = ex.value ? 'none' : ''; });
			document.querySelector('.js-wp-hint').style.display = wpFresh ? '' : 'none';
			var pt = prepareTexts[type.value] || '';
			document.querySelector('.js-prepare').style.display = pt && !wpFresh ? '' : 'none';
			document.querySelector('.js-prepare-text').textContent = pt + '.';
			var dbBox = document.querySelector('.js-db');
			if (dbBox) {
				dbBox.style.display = types[type.value].db && rt.value !== 'static' && !wpFresh ? '' : 'none';
				document.querySelector('.js-db-fields').style.display = cdb.checked ? '' : 'none';
				document.querySelector('.js-db-target').textContent = 'to ' + dbTargets[type.value] + '.';
			}
		}
		[dbn, dbu].forEach(function (i) { if (i) i.addEventListener('input', function () { i.setAttribute('data-touched', '1'); }); });
		if (dbn && dbn.value) { dbn.setAttribute('data-touched', '1'); dbu.setAttribute('data-touched', '1'); }
		var gen = document.getElementById('db_gen');
		if (gen) gen.addEventListener('click', function () {
			var c = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789', a = new Uint32Array(24), p = '';
			crypto.getRandomValues(a); a.forEach(function (x) { p += c[x % c.length]; });
			document.getElementById('db_password').value = p;
		});
		ex.addEventListener('change', function () { suggest(); sync(); }); nd.addEventListener('input', suggest);
		type.addEventListener('change', sync); rt.addEventListener('change', sync); repo.addEventListener('input', sync);
		if (cdb) cdb.addEventListener('change', sync);
		suggest(); sync();
	})();
	</script>
	<?php
	return;
}

/* ---------------------------------------------------------------------- */
/* Views for one site                                                      */
/* ---------------------------------------------------------------------- */

if ( in_array( $view, [ 'site', 'settings', 'env', 'deploy', 'applog' ], true ) ) {
	$site_url = $self . $q( [ 'view' => 'site', 'domain' => $domain ] );

	/* ---------------- Deployment log ---------------- */
	if ( $view === 'deploy' ) {
		$id = (int) ( $_GET['id'] ?? 0 );
		[ $ok, $res ] = $invoke( 'sites_deploy_log', $domain, $id );
		$running = $ok && in_array( $res['deployment']['status'], [ 'queued', 'running' ], true );
		$back_bar( $site_url, $domain, '<a class="button button-secondary" href="' . $h( $self . $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $id ] ) ) . '"><i class="fas fa-rotate-right icon-green"></i>Refresh</a>' );
		?>
		<div class="container">
			<?php $show_flash(); ?>
			<?php if ( ! $ok ) { ?>
				<div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $res ) ?></p></div>
			<?php } else { $d = $res['deployment']; ?>
				<h1 class="u-mb10">Deployment #<?= (int) $d['id'] ?> <span style="font-size:.6em;font-weight:normal;margin-left:10px"><?= $status_badge( $d ) ?></span></h1>
				<p class="u-mb20">
					<?= $h( $domain ) ?> · branch <code><?= $h( $d['branch'] ) ?></code> · <?= $h( $d['trigger'] ) ?>
					<?php if ( $d['started'] ) { ?> · started <?= $h( $d['started'] ) ?> · <?= $h( $duration( $d ) ) ?><?php } ?>
					<?php if ( $d['commit'] ) { ?> · <code><?= $h( $d['commit'] ) ?></code> <?= $h( $d['message'] ) ?><?php } ?>
				</p>
								<?php if ( ! empty( $d['release'] ) ) { ?><p class="u-mb10 hint">Release <code><?= $h( $d['release'] ) ?></code> (zero-downtime)</p><?php } ?>
				<pre id="hcpp-log" style="height:65vh;<?= $pre_style ?>"><?= $res['log'] === '' ? ( $d['status'] === 'queued' ? 'Queued: waiting for the current deployment of this site to finish…' : ( $running ? 'Waiting for output…' : '(no output)' ) ) : $h( $res['log'] ) ?></pre>
				<?php if ( $running ) { ?><p class="hint u-mt10"><i class="fas fa-spinner fa-spin u-mr5"></i>This page refreshes every 3 seconds until the deployment finishes.</p><?php } ?>
				<script>
				var l = document.getElementById('hcpp-log'); l.scrollTop = l.scrollHeight;
				<?php if ( $running ) { ?>setTimeout(function () { location.reload(); }, 3000);<?php } ?>
				</script>
			<?php } ?>
		</div>
		<?php
		return;
	}

	/* ---------------- Node app log ---------------- */
	if ( $view === 'applog' ) {
		[ $ok, $log ] = $invoke( 'sites_app_log', $domain );
		$back_bar( $site_url, $domain, '<a class="button button-secondary" href="' . $h( $self . $q( [ 'view' => 'applog', 'domain' => $domain ] ) ) . '"><i class="fas fa-rotate-right icon-green"></i>Refresh</a>' );
		?>
		<div class="container">
			<h1 class="u-mb20">Node app log · <?= $h( $domain ) ?></h1>
			<?php if ( ! $ok ) { ?>
				<div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $log ) ?></p></div>
			<?php } else { ?>
				<pre id="hcpp-log" style="height:70vh;<?= $pre_style ?>"><?= $log === '' ? '(empty)' : $h( $log ) ?></pre>
				<script>var l = document.getElementById('hcpp-log'); l.scrollTop = l.scrollHeight;</script>
			<?php } ?>
		</div>
		<?php
		return;
	}

	[ $ok, $site ] = $invoke( 'sites_get', $domain );
	if ( ! $ok ) {
		$back_bar( $self, 'Sites' );
		echo '<div class="container">';
		$show_flash();
		echo '<div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation"></i><p>' . $h( $site ) . '</p></div></div>';
		return;
	}

	/* ---------------- Environment (.env) ---------------- */
	if ( $view === 'env' ) {
		[ $ok, $env ] = $invoke( 'sites_env_get', $domain );
		$back_bar( $site_url, $domain, '<button type="submit" class="button" form="main-form"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>' );
		?>
		<div class="container">
			<form id="main-form" method="post" action="<?= $h( $self ) ?>">
				<input type="hidden" name="token" value="<?= $token ?>">
				<input type="hidden" name="hcpp_action" value="env_save">
				<input type="hidden" name="domain" value="<?= $h( $domain ) ?>">
				<h1 class="u-mb10">Environment · <?= $h( $domain ) ?></h1>
				<p class="hint u-mb20">public_html/.env · saved as your user with permissions 640.
					<?php if ( $site['type'] === 'laravel' ) { ?>If you cache config (<code>artisan optimize</code>), deploy again for changes to take effect.<?php } ?></p>
				<?php $show_flash(); ?>
				<?php if ( ! $ok ) { ?>
					<div class="alert alert-danger u-mb20" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $env ) ?></p></div>
				<?php } else {
					$content = $env['exists'] ? $env['content'] : $env['example'];
					if ( ! $env['exists'] ) { ?>
						<div class="alert alert-info u-mb10" role="alert"><i class="fas fa-circle-info"></i><p>There is no .env yet.<?= $env['example'] !== '' ? ' It is pre-filled from .env.example: review it and save.' : '' ?></p></div>
					<?php } ?>
					<textarea name="content" class="form-control u-mb10" rows="28" spellcheck="false" style="font-family:monospace;font-size:.85em;white-space:pre;"><?= $h( $content ) ?></textarea>
					<?php if ( $site['runtime'] === 'node' ) { ?>
						<div class="form-check"><input class="form-check-input" type="checkbox" name="restart" id="restart" value="1" checked><label for="restart">Restart the Node app after saving</label></div>
					<?php } ?>
				<?php } ?>
			</form>
		</div>
		<?php
		return;
	}

	/* ---------------- Settings + deploy script ---------------- */
	if ( $view === 'settings' ) {
		$f = $site;
		if ( isset( $_SESSION['hcpp_sites_form'] ) ) {
			$f = array_merge( $f, array_intersect_key( $_SESSION['hcpp_sites_form'], array_flip( [ 'type', 'runtime', 'repo', 'branch', 'web_dir', 'php', 'node', 'start_cmd' ] ) ) );
			$f['reload_fpm'] = ! empty( $_SESSION['hcpp_sites_form']['reload_fpm'] );
			$f['zero_downtime'] = ! empty( $_SESSION['hcpp_sites_form']['zero_downtime'] );
			$f['releases_keep'] = (string) ( $_SESSION['hcpp_sites_form']['releases_keep'] ?? '1' );
			$f['shared_paths'] = preg_split( '/\r?\n/', trim( (string) ( $_SESSION['hcpp_sites_form']['shared_paths'] ?? '' ) ) );
			unset( $_SESSION['hcpp_sites_form'] );
		}
		$f['_php_templates'] = $site['php_templates'];
		$f['_node_versions'] = $site['node_versions'];
		$back_bar( $site_url, $domain, '<button type="submit" class="button" form="main-form"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>' );
		?>
		<div class="container">
			<form id="main-form" method="post" action="<?= $h( $self ) ?>">
				<input type="hidden" name="token" value="<?= $token ?>">
				<input type="hidden" name="hcpp_action" value="update">
				<input type="hidden" name="domain" value="<?= $h( $domain ) ?>">
				<div class="form-container">
					<h1 class="u-mb20">Settings · <?= $h( $domain ) ?></h1>
					<?php $show_flash(); ?>
					<?php $site_fields( $f, false ); ?>
					<div class="form-check u-mb10 js-php">
						<input class="form-check-input" type="checkbox" name="reload_fpm" id="reload_fpm" value="1" <?= ! empty( $f['reload_fpm'] ) ? 'checked' : '' ?>>
						<label for="reload_fpm">Reload PHP-FPM after each deployment <span class="hint">(clears OPcache)</span></label>
					</div>
										<h2 class="u-mt20 u-mb10" style="font-size:1.1em;font-weight:600;"><i class="fas fa-layer-group u-mr5"></i>Zero-downtime deployments</h2>
					<div class="form-check u-mb10">
						<input class="form-check-input" type="checkbox" name="zero_downtime" id="zero_downtime" value="1" <?= ! empty( $f['zero_downtime'] ) ? 'checked' : '' ?>>
						<label for="zero_downtime">Build each deployment in a new release folder and switch to it only when the deploy script succeeds</label>
					</div>
					<p class="hint u-mb10">Releases live in <code>public_html/releases</code>, and <code>public_html/current</code> points at the live one; a failed deployment never touches the live site. Needs a git repository.
						On the first release of a site deployed in place, its old files are moved to <code>private/sites-inplace-…</code>; point cron jobs and queue workers at <code>public_html/current</code>.</p>
					<div class="js-zd">
						<div class="u-mb10">
							<label for="releases_keep" class="form-label">Releases to keep <span class="hint">(including the live one; keep 2 or more to be able to roll back)</span></label>
							<input type="number" class="form-control" name="releases_keep" id="releases_keep" min="1" max="20" value="<?= (int) ( $f['releases_keep'] ?? 1 ) ?>" style="max-width:8em">
						</div>
						<div class="u-mb10">
							<label for="shared_paths" class="form-label">Shared files and folders <span class="hint">(one per line; kept in public_html/shared and linked into every release)</span></label>
							<textarea class="form-control" name="shared_paths" id="shared_paths" rows="4" spellcheck="false" style="font-family:monospace"><?= $h( implode( "\n", $f['shared_paths'] ?? HcppSites::default_shared( $f['type'] ) ) ) ?></textarea>
						</div>
					</div>
					<script>
					(function () {
						var cb = document.getElementById('zero_downtime');
						function s() { document.querySelectorAll('.js-zd').forEach(function (e) { e.style.display = cb.checked ? '' : 'none'; }); }
						cb.addEventListener('change', s); s();
					})();
					</script>
					<p class="hint u-mt20">The deploy script is edited on the <a href="<?= $h( $site_url . '#deploy-script' ) ?>">site page</a>.</p>
				</div>
			</form>

		</div>
		<?php
		$fields_script();
		return;
	}

	/* ---------------- Site overview ---------------- */
	$branches = null;
	$branch_error = '';
	if ( ! empty( $_GET['branches'] ) && $site['repo'] !== '' ) {
		[ $okb, $resb ] = $invoke( 'sites_branches', $domain );
		if ( $okb ) $branches = $resb; else $branch_error = $resb;
	}
	$last = $site['deployments'][0] ?? null;
	$running = $last && in_array( $last['status'], [ 'queued', 'running' ], true );
	$scheme = $site['hestia']['ssl'] ? 'https' : 'http';
	$host = preg_replace( '/[^A-Za-z0-9.:\[\]-]/', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
	$hook = 'https://' . $host . '/sites-webhook/?' . http_build_query( [ 'u' => $pu, 'd' => $domain, 't' => $site['token'] ] );
	$git = $site['git'];
	$deploy_btn = $running
		? '<a class="button" href="' . $h( $self . $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $last['id'] ] ) ) . '"><i class="fas fa-spinner fa-spin"></i>Deploying…</a>'
		: $post_button( [ 'hcpp_action' => 'deploy', 'domain' => $domain ], 'fa-rocket icon-purple', 'Deploy Now', '', true );
	?>
	<div class="toolbar">
		<div class="toolbar-inner">
			<div class="toolbar-buttons">
				<a class="button button-secondary button-back" href="<?= $h( $self ) ?>"><i class="fas fa-arrow-left icon-blue"></i>Sites</a>
				<a class="button button-secondary" href="<?= $h( $self . $q( [ 'view' => 'settings', 'domain' => $domain ] ) ) ?>"><i class="fas fa-sliders icon-orange"></i>Settings</a>
				<a class="button button-secondary" href="#deploy-script"><i class="fas fa-terminal icon-purple"></i>Deploy Script</a>
				<a class="button button-secondary" href="<?= $h( $self . $q( [ 'view' => 'env', 'domain' => $domain ] ) ) ?>"><i class="fas fa-key icon-orange"></i>Environment</a>
				<a class="button button-secondary" href="/edit/web/?<?= $h( http_build_query( [ 'domain' => $domain, 'token' => $_SESSION['token'] ?? '' ] ) ) ?>"><i class="fas fa-pencil icon-blue"></i>Web domain</a>
				<a class="button button-secondary" href="/fm/?path=<?= $h( rawurlencode( "/home/$pu/web/$domain/public_html" ) ) ?>"><i class="fas fa-folder-open icon-blue"></i>Files</a>
			</div>
			<div class="toolbar-buttons"><?= $deploy_btn ?></div>
		</div>
	</div>
	<div class="container">
		<?php $show_flash(); ?>
		<h1 class="u-mb5"><?= $type_icon( $site['type'] ) ?><a href="<?= $h( "$scheme://$domain" ) ?>" target="_blank" rel="noopener"><?= $h( $domain ) ?> <i class="fas fa-arrow-up-right-from-square" style="font-size:.5em;vertical-align:middle"></i></a></h1>
		<p class="u-mb20">
			<?= $h( $types[ $site['type'] ]['label'] ?? $site['type'] ) ?> · <?= $h( $runtimes[ $site['runtime'] ] ?? $site['runtime'] ) ?>
			<?php if ( $site['runtime'] === 'php' ) { ?> · <?= $h( $site['php'] === 'default' ? 'PHP default' : str_replace( [ 'PHP-', '_' ], [ 'PHP ', '.' ], $site['php'] ) ) ?><?php } ?>
			<?php if ( $site['runtime'] !== 'php' && $site['node'] ) { ?> · Node <?= $h( $site['node'] ) ?><?php } ?>
			<?php if ( $site['runtime'] !== 'node' ) { ?> · serves <code>public_html<?= ! empty( $site['zero_downtime'] ) ? '/current' : '' ?><?= $site['web_dir'] !== '' ? '/' . $h( $site['web_dir'] ) : '' ?></code><?php } ?>
			<?php if ( ! empty( $site['zero_downtime'] ) ) { ?> · <i class="fas fa-layer-group icon-green"></i> zero-downtime<?php } ?>
			<?php if ( $site['hestia']['suspended'] ) { ?> · <span class="icon-red">Suspended</span><?php } ?>
		</p>

		<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px" class="u-mb20">
			<!-- Repository & branch -->
			<div style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:16px">
				<h2 class="u-mb10" style="font-size:1.1em;font-weight:600;"><i class="fas fa-code-branch u-mr5"></i>Repository</h2>
				<?php if ( $site['repo'] === '' ) { ?>
					<p>No repository. Add one under <a href="<?= $h( $self . $q( [ 'view' => 'settings', 'domain' => $domain ] ) ) ?>">Settings</a> to deploy from git.</p>
				<?php } else { ?>
					<p class="u-mb5" style="word-break:break-all"><code><?= $h( $repo_label( $site['repo'] ) ) ?></code></p>
					<p class="u-mb10">Branch <b><?= $h( $site['branch'] ) ?></b>
						<?php if ( $git && $git['branch'] !== $site['branch'] ) { ?><span class="hint">(checked out: <?= $h( $git['branch'] ) ?> until the next deployment)</span><?php } ?></p>
					<?php if ( $git && $git['hash'] ) { ?>
						<p class="u-mb10"><code><?= $h( $git['short'] ) ?></code> <?= $h( $git['subject'] ) ?><br><small><?= $h( $git['author'] ) ?>, <?= $h( $git['when'] ) ?></small></p>
					<?php } elseif ( ! $git ) { ?>
						<p class="u-mb10 hint">Not cloned yet: the next deployment clones it into public_html.</p>
					<?php } ?>
					<form method="post" action="<?= $h( $self ) ?>">
						<input type="hidden" name="token" value="<?= $token ?>">
						<input type="hidden" name="hcpp_action" value="switch_branch">
						<input type="hidden" name="domain" value="<?= $h( $domain ) ?>">
						<label for="sw-branch" class="form-label">Switch branch</label>
						<div style="display:flex;gap:8px;align-items:center" class="u-mb5">
							<?php if ( is_array( $branches ) ) { ?>
								<select class="form-select" name="branch" id="sw-branch">
									<?php foreach ( $branches as $b ) { ?><option value="<?= $h( $b ) ?>" <?= $b === $site['branch'] ? 'selected' : '' ?>><?= $h( $b ) ?></option><?php } ?>
								</select>
							<?php } else { ?>
								<input type="text" class="form-control" name="branch" id="sw-branch" value="<?= $h( $site['branch'] ) ?>" spellcheck="false">
								<a class="button button-secondary" href="<?= $h( $self . $q( [ 'view' => 'site', 'domain' => $domain, 'branches' => 1 ] ) ) ?>" title="List the repository's branches"><i class="fas fa-list"></i>Branches</a>
							<?php } ?>
							<button type="submit" class="button button-secondary"><i class="fas fa-shuffle icon-green"></i>Switch</button>
						</div>
						<div class="form-check"><input class="form-check-input" type="checkbox" name="deploy" id="sw-deploy" value="1" checked><label for="sw-deploy">Deploy right away</label></div>
						<?php if ( $branch_error ) { ?><p class="u-mt10 icon-red"><?= $h( $branch_error ) ?></p><?php } ?>
					</form>
				<?php } ?>
			</div>

			<!-- Quick deploy -->
			<div style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:16px">
				<h2 class="u-mb10" style="font-size:1.1em;font-weight:600;"><i class="fas fa-bolt u-mr5"></i>Quick deploy</h2>
				<?php if ( empty( $site['quick_deploy'] ) ) { ?>
					<p class="u-mb10">Deploy automatically when you push to <b><?= $h( $site['branch'] ) ?></b>, through a webhook in GitHub, GitLab, Bitbucket or Gitea.</p>
					<?= $post_button( [ 'hcpp_action' => 'quick_deploy', 'domain' => $domain, 'op' => 'on' ], 'fa-toggle-off icon-gray', 'Enable quick deploy', '', true ) ?>
				<?php } else { ?>
					<p class="u-mb5"><i class="fas fa-circle-check icon-green u-mr5"></i>On: pushes to <b><?= $h( $site['branch'] ) ?></b> deploy the site.</p>
					<label class="form-label">Webhook URL <span class="hint">(content type application/json, push events)</span></label>
					<input type="text" class="form-control u-mb10" readonly value="<?= $h( $hook ) ?>" onclick="this.select()" style="font-family:monospace;font-size:.8em">
					<p class="hint u-mb10">Your repository host must reach this panel's address and port. Keep the URL secret: it can start deployments.</p>
					<?= $post_button( [ 'hcpp_action' => 'quick_deploy', 'domain' => $domain, 'op' => 'off' ], 'fa-toggle-on icon-green', 'Disable', '', true ) ?>
					<?= $post_button( [ 'hcpp_action' => 'regen_token', 'domain' => $domain ], 'fa-arrows-rotate icon-orange', 'New URL', 'Create a new webhook URL? The current one stops working.', true ) ?>
				<?php } ?>
			</div>

			<?php if ( $site['runtime'] === 'node' ) { $app = $site['app']; ?>
			<!-- Node server -->
			<div style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:16px">
				<h2 class="u-mb10" style="font-size:1.1em;font-weight:600;"><i class="fab fa-node-js u-mr5"></i>Node server</h2>
				<p class="u-mb5"><?= $app_badge( $app ) ?><?php if ( $app && $app['info'] ) { ?> <small>(<?= $h( $app['info'] ) ?>)</small><?php } ?></p>
				<p class="u-mb10"><code><?= $h( $site['start_cmd'] ) ?></code><br><small>Listening port <?= (int) $site['port'] ?> · nginx proxies <?= $h( $domain ) ?> to it</small></p>
				<?php if ( empty( $site['started'] ) ) { ?>
					<p class="hint u-mb10">Not started: it starts after the first successful deployment (or start it now).</p>
				<?php } ?>
				<?php if ( $app && $app['state'] === 'RUNNING' ) { ?>
					<?= $post_button( [ 'hcpp_action' => 'app_ctl', 'domain' => $domain, 'op' => 'restart' ], 'fa-rotate icon-green', 'Restart', '', true ) ?>
					<?= $post_button( [ 'hcpp_action' => 'app_ctl', 'domain' => $domain, 'op' => 'stop' ], 'fa-stop icon-red', 'Stop', 'Stop the Node app? The site is down until you start it.', true ) ?>
				<?php } else { ?>
					<?= $post_button( [ 'hcpp_action' => 'app_ctl', 'domain' => $domain, 'op' => 'start' ], 'fa-play icon-green', 'Start', '', true ) ?>
				<?php } ?>
				<a class="button button-secondary" href="<?= $h( $self . $q( [ 'view' => 'applog', 'domain' => $domain ] ) ) ?>"><i class="fas fa-file-lines icon-blue"></i>Log</a>
			</div>
			<?php } ?>
		</div>

		<?php if ( ! empty( $site['zero_downtime'] ) ) { $rels = $site['releases'] ?? []; ?>
		<div id="releases" class="u-mb20" style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:16px">
			<h2 class="u-mb10" style="font-size:1.1em;font-weight:600;"><i class="fas fa-layer-group u-mr5"></i>Releases</h2>
			<p class="hint u-mb10">Keeping <?= (int) ( $site['releases_keep'] ?? 1 ) ?> release<?= (int) ( $site['releases_keep'] ?? 1 ) === 1 ? '' : 's' ?> (change it in <a href="<?= $h( $self . $q( [ 'view' => 'settings', 'domain' => $domain ] ) ) ?>">Settings</a>).
				Shared: <?= ! empty( $site['shared_paths'] ) ? '<code>' . implode( '</code>, <code>', array_map( $h, $site['shared_paths'] ) ) . '</code>' : 'nothing' ?>.</p>
			<?php if ( ! $rels ) { ?>
				<p>No release yet: the next deployment creates the first one and switches the site to it.</p>
			<?php } else { ?>
				<div class="units-table">
					<?php foreach ( $rels as $r ) { ?>
					<div class="units-table-row">
						<div class="units-table-cell u-text-bold"><code><?= $h( $r['name'] ) ?></code></div>
						<div class="units-table-cell"><?= $h( $r['date'] ) ?></div>
						<div class="units-table-cell"><?php if ( $r['commit'] ) { ?><code><?= $h( $r['commit'] ) ?></code> <small><?= $h( mb_strimwidth( (string) $r['message'], 0, 60, '…' ) ) ?></small><?php } ?><?php if ( $r['deploy'] ) { ?> <a href="<?= $h( $self . $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $r['deploy'] ] ) ) ?>">#<?= (int) $r['deploy'] ?></a><?php } ?></div>
						<div class="units-table-cell">
							<?php if ( $r['current'] ) { ?>
								<i class="fas fa-circle-check icon-green u-mr5"></i>Live
							<?php } elseif ( ! $running ) { ?>
								<?= $post_button( [ 'hcpp_action' => 'activate', 'domain' => $domain, 'release' => $r['name'] ], 'fa-rotate-left icon-orange', 'Activate', 'Roll back: make release ' . $r['name'] . ' live again? Shared files (.env, storage ...) and database migrations are not rolled back.', true ) ?>
							<?php } ?>
						</div>
					</div>
					<?php } ?>
				</div>
			<?php } ?>
		</div>
		<?php } ?>

		<?php
		$script_text = $_SESSION['hcpp_sites_script'] ?? $site['script'];
		unset( $_SESSION['hcpp_sites_script'] );
		?>
		<div id="deploy-script" class="u-mb20" style="border:1px solid rgba(128,128,128,.25);border-radius:6px;padding:16px">
			<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px" class="u-mb10">
				<h2 style="font-size:1.1em;font-weight:600;margin:0"><i class="fas fa-terminal u-mr5"></i>Deploy Script</h2>
				<span class="hint js-script-state"><?= ! empty( $site['script_updated'] ) ? 'Last saved ' . $h( $ago( $site['script_updated'] ) ) : '' ?></span>
			</div>
			<?php if ( ! empty( $site['zero_downtime'] ) ) { ?>
			<p class="hint u-mb10">Runs with bash as <b><?= $h( $pu ) ?></b> in the new release (<code>$SITE_PATH</code>, already checked out at the latest <b><?= $h( $site['branch'] ) ?></b> with shared files linked) and stops at the first failing command.
				The site switches to the release only if the script succeeds.
			<?php } else { ?>
			<p class="hint u-mb10">Runs with bash in <code>public_html</code> as <b><?= $h( $pu ) ?></b> on every deployment and stops at the first failing command.
				<?php if ( $site['repo'] !== '' ) { ?>Before it runs, the repository is cloned on the first deployment, or the branch is fetched and checked out.<?php } ?>
			<?php } ?>
				<?php if ( $site['runtime'] === 'node' ) { ?>The Node app is restarted after a successful run.<?php } elseif ( $site['runtime'] === 'php' && ! empty( $site['reload_fpm'] ) ) { ?>PHP-FPM is reloaded after a successful run.<?php } ?></p>
			<form method="post" action="<?= $h( $self ) ?>" id="script-form">
				<input type="hidden" name="token" value="<?= $token ?>">
				<input type="hidden" name="hcpp_action" value="save_script">
				<input type="hidden" name="domain" value="<?= $h( $domain ) ?>">
				<div class="hcpp-editor" style="display:flex;border-radius:4px;overflow:hidden;background:#1e1f22;border:1px solid #333">
					<pre class="js-gutter" aria-hidden="true" style="margin:0;padding:12px 8px 12px 12px;color:#6b6f76;text-align:right;user-select:none;font:13px/1.55 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;overflow:hidden;min-width:3em;background:#191a1c">1</pre>
					<textarea name="script" class="js-script" rows="18" spellcheck="false" autocomplete="off" wrap="off"
						style="flex:1;margin:0;border:0;outline:0;resize:vertical;padding:12px;background:transparent;color:#e6e6e6;caret-color:#fff;font:13px/1.55 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre;tab-size:4;min-height:320px"><?= $h( $script_text ) ?></textarea>
				</div>
				<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center" class="u-mt10">
					<button type="submit" name="op" value="save" class="button button-secondary"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>
					<?php if ( ! $running ) { ?><button type="submit" name="op" value="deploy" class="button"><i class="fas fa-rocket icon-purple"></i>Save &amp; Deploy</button><?php } ?>
					<button type="submit" name="op" value="reset" class="button button-secondary" onclick="return confirm('Replace the script with the default for <?= $h( $types[ $site['type'] ]['label'] ?? 'this type' ) ?>? Your changes are lost.')"><i class="fas fa-rotate-left icon-orange"></i>Reset to default</button>
					<span class="hint" style="margin-left:auto">Ctrl/⌘+S saves · Tab indents</span>
				</div>
			</form>
			<details class="u-mt10">
				<summary class="hint" style="cursor:pointer">Available variables</summary>
				<table class="u-mt10" style="font-size:.9em">
					<?php foreach ( [
												'$SITE_PATH' => ! empty( $site['zero_downtime'] ) ? "the new release: /home/$pu/web/$domain/public_html/releases/<YmdHis>" : "/home/$pu/web/$domain/public_html",
						'$SITE_BRANCH' => $site['branch'],
						'$SITE_REPO' => $site['repo'] !== '' ? $repo_label( $site['repo'] ) : '(none)',
						'$SITE_DOMAIN' => $domain,
						'$SITE_URL' => "$scheme://$domain",
						'$SITE_WEB_DIR' => $site['web_dir'] !== '' ? $site['web_dir'] : '(public_html)',
						'$SITE_PHP' => 'PHP binary of the site\'s PHP version',
						'$SITE_COMPOSER' => 'Composer, run with that PHP',
						'node / npm' => $site['node'] !== '' ? 'Node ' . $site['node'] : 'system Node',
						'$SITE_DEPLOY_ID' => 'Number of this deployment',
					] + ( ! empty( $site['zero_downtime'] ) ? [
						'$SITE_RELEASE_NAME' => 'Release folder name (YmdHis)',
						'$SITE_SHARED' => "/home/$pu/web/$domain/public_html/shared",
						'$SITE_CURRENT' => "/home/$pu/web/$domain/public_html/current (still the previous release while the script runs)",
						'$SITE_BASE' => "/home/$pu/web/$domain/public_html",
					] : [] ) as $k => $v ) { ?>
						<tr><td style="padding:2px 16px 2px 0"><code><?= $h( $k ) ?></code></td><td><?= $h( $v ) ?></td></tr>
					<?php } ?>
				</table>
			</details>
		</div>
		<script>
		(function () {
			var ta = document.querySelector('.js-script'), gut = document.querySelector('.js-gutter'), form = document.getElementById('script-form');
			var state = document.querySelector('.js-script-state'), saved = ta.value, dirty = false;
			function lines() {
				var n = ta.value.split('\n').length, out = '';
				for (var i = 1; i <= n; i++) out += i + '\n';
				gut.textContent = out;
				gut.style.height = ta.offsetHeight + 'px';
				gut.scrollTop = ta.scrollTop;
			}
			function mark() {
				dirty = ta.value !== saved;
				state.textContent = dirty ? 'Unsaved changes' : state.getAttribute('data-saved') || state.textContent;
				state.style.color = dirty ? '#e0a100' : '';
			}
			state.setAttribute('data-saved', state.textContent);
			ta.addEventListener('input', function () { lines(); mark(); });
			ta.addEventListener('scroll', function () { gut.scrollTop = ta.scrollTop; });
			new ResizeObserver(lines).observe(ta);
			ta.addEventListener('keydown', function (e) {
				if (e.key === 'Tab' && !e.ctrlKey && !e.metaKey && !e.altKey) {
					e.preventDefault();
					var s = ta.selectionStart, en = ta.selectionEnd, v = ta.value;
					if (s === en && !e.shiftKey) {
						ta.setRangeText('    ', s, en, 'end');
					} else {
						// Indent / outdent the selected lines.
						var ls = v.lastIndexOf('\n', s - 1) + 1, block = v.substring(ls, en);
						var nb = e.shiftKey ? block.replace(/^ {1,4}/gm, '') : block.replace(/^/gm, '    ');
						ta.setRangeText(nb, ls, en, 'select');
					}
					lines(); mark();
				}
				if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
					e.preventDefault();
					form.querySelector('button[value="save"]').click();
				}
			});
			form.addEventListener('submit', function () { dirty = false; });
			window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
			lines();
		})();
		</script>

		<h2 class="u-mb10" style="font-size:1.2em;font-weight:600;"><i class="fas fa-clock-rotate-left u-mr5"></i>Deployments</h2>
		<?php if ( ! $site['deployments'] ) { ?>
			<p class="u-mb20">No deployments yet. Press <b>Deploy Now</b> to run the deploy script.</p>
		<?php } else { ?>
		<div class="units-table u-mb20">
			<div class="units-table-header">
				<div class="units-table-cell">#</div>
				<div class="units-table-cell"></div>
				<div class="units-table-cell">Status</div>
				<div class="units-table-cell">Commit</div>
				<div class="units-table-cell">Branch</div>
				<div class="units-table-cell">Trigger</div>
				<div class="units-table-cell">Started</div>
				<div class="units-table-cell">Duration</div>
			</div>
			<?php foreach ( $site['deployments'] as $d ) { $log_url = $self . $q( [ 'view' => 'deploy', 'domain' => $domain, 'id' => $d['id'] ] ); ?>
			<div class="units-table-row">
				<div class="units-table-cell units-table-heading-cell u-text-bold"><a href="<?= $h( $log_url ) ?>">#<?= (int) $d['id'] ?></a></div>
				<div class="units-table-cell">
					<ul class="units-table-row-actions">
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( $log_url ) ?>" title="Log"><i class="fas fa-file-lines icon-blue"></i><span class="u-hide-desktop">Log</span></a></li>
					</ul>
				</div>
				<div class="units-table-cell"><?= $status_badge( $d ) ?></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Commit: </span><?php if ( $d['commit'] ) { ?><code><?= $h( $d['commit'] ) ?></code> <small><?= $h( mb_strimwidth( (string) $d['message'], 0, 60, '…' ) ) ?></small><?php } elseif ( ! empty( $d['message'] ) && $d['status'] === 'failed' ) { ?><small><?= $h( $d['message'] ) ?></small><?php } ?></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Branch: </span><?= $h( $d['branch'] ) ?></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Trigger: </span><?= $h( $d['trigger'] ) ?></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Started: </span><span title="<?= $h( $d['started'] ?: $d['queued'] ) ?>"><?= $h( $ago( $d['started'] ?: $d['queued'] ) ) ?></span></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Duration: </span><?= $h( $duration( $d ) ) ?></div>
			</div>
			<?php } ?>
		</div>
		<?php } ?>

		<p class="u-mt20">
			<?= $post_button( [ 'hcpp_action' => 'remove', 'domain' => $domain ], 'fa-link-slash icon-red', 'Stop managing this site', "Stop managing $domain in Sites? Its files, database and web domain are kept; a Node app is stopped and the domain goes back to Hestia's default proxy. To delete the domain itself, use the WEB tab.", true ) ?>
		</p>
	</div>
	<?php if ( $running ) { ?><script>setTimeout(function () { if (document.querySelector('.js-script').value === document.querySelector('.js-script').defaultValue) location.reload(); }, 5000);</script><?php } ?>
	<?php
	return;
}

/* ---------------------------------------------------------------------- */
/* Default view: all sites                                                 */
/* ---------------------------------------------------------------------- */

[ $ok_list, $list ] = $invoke( 'sites_list' );
$any_running = false;
?>
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<a class="button button-secondary button-back" href="/list/web/"><i class="fas fa-arrow-left icon-blue"></i>Web</a>
			<a class="button button-secondary" href="<?= $h( $self . '&view=new' ) ?>"><i class="fas fa-circle-plus icon-green"></i>New Site</a>
			<a class="button button-secondary" href="<?= $h( $self ) ?>"><i class="fas fa-rotate-right icon-green"></i>Refresh</a>
		</div>
	</div>
</div>
<div class="container">
	<?php $show_flash(); ?>
	<h2 class="u-mb10" style="font-size:1.2em;font-weight:600;"><i class="fas fa-rocket u-mr5"></i>Sites</h2>
	<?php if ( ! $ok_list ) { ?>
		<div class="alert alert-danger u-mb20" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $list ) ?></p></div>
	<?php } elseif ( ! $list['sites'] ) { ?>
		<p class="u-mb20">No sites yet. Use <b>New Site</b> to add one.</p>
	<?php } else { ?>
	<div class="units-table u-mb20">
		<div class="units-table-header">
			<div class="units-table-cell">Site</div>
			<div class="units-table-cell"></div>
			<div class="units-table-cell">Type</div>
			<div class="units-table-cell">Repository</div>
			<div class="units-table-cell">Branch</div>
			<div class="units-table-cell">Last deployment</div>
			<div class="units-table-cell"></div>
		</div>
		<?php foreach ( $list['sites'] as $s ) {
			$d = $s['last_deploy'];
			if ( $d && in_array( $d['status'], [ 'queued', 'running' ], true ) ) $any_running = true;
			$url = $self . $q( [ 'view' => 'site', 'domain' => $s['domain'] ] );
			?>
			<div class="units-table-row <?= $s['suspended'] ? 'disabled' : '' ?>">
				<div class="units-table-cell units-table-heading-cell u-text-bold">
					<?= $type_icon( $s['type'] ) ?><a href="<?= $h( $url ) ?>"><?= $h( $s['domain'] ) ?></a>
					<?php if ( $s['ssl'] ) { ?><i class="fas fa-lock icon-green" title="SSL" style="font-size:.75em;margin-left:4px"></i><?php } ?>
				</div>
				<div class="units-table-cell">
					<ul class="units-table-row-actions">
						<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'deploy', 'domain' => $s['domain'], 'from' => 'list' ], 'fa-rocket icon-purple', 'Deploy now' ) ?></li>
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( $url ) ?>" title="Manage"><i class="fas fa-gauge icon-blue"></i><span class="u-hide-desktop">Manage</span></a></li>
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( $self . $q( [ 'view' => 'settings', 'domain' => $s['domain'] ] ) ) ?>" title="Settings &amp; deploy script"><i class="fas fa-sliders icon-orange"></i><span class="u-hide-desktop">Settings</span></a></li>
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( ( $s['ssl'] ? 'https' : 'http' ) . '://' . $s['domain'] ) ?>" target="_blank" rel="noopener" title="Open site"><i class="fas fa-arrow-up-right-from-square icon-green"></i><span class="u-hide-desktop">Open</span></a></li>
					</ul>
				</div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Type: </span><?= $h( $types[ $s['type'] ]['label'] ?? $s['type'] ) ?><?php if ( $s['app'] ) { ?><br><small><?= $app_badge( $s['app'] ) ?></small><?php } ?></div>
				<div class="units-table-cell" style="word-break:break-all"><span class="u-hide-desktop u-text-bold">Repository: </span><?= $s['repo'] !== '' ? '<code>' . $h( $repo_label( $s['repo'] ) ) . '</code>' : '<span style="opacity:.6">—</span>' ?><?php if ( ! empty( $s['quick_deploy'] ) ) { ?> <i class="fas fa-bolt icon-orange" title="Quick deploy on"></i><?php } ?></div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Branch: </span><?= $s['repo'] !== '' ? '<i class="fas fa-code-branch u-mr5" style="opacity:.6"></i>' . $h( $s['branch'] ) : '' ?></div>
				<div class="units-table-cell">
					<?php if ( $d ) { ?><a href="<?= $h( $self . $q( [ 'view' => 'deploy', 'domain' => $s['domain'], 'id' => $d['id'] ] ) ) ?>"><?= $status_badge( $d ) ?></a><br><small><?= $h( $ago( $d['finished'] ?: ( $d['started'] ?: $d['queued'] ) ) ) ?><?= $d['commit'] ? ' · ' . $h( $d['commit'] ) : '' ?></small><?php } else { echo $status_badge( null ); } ?>
				</div>
				<div class="units-table-cell u-text-right">
					<?php if ( $d && in_array( $d['status'], [ 'queued', 'running' ], true ) ) { ?>
						<a class="button button-secondary" href="<?= $h( $self . $q( [ 'view' => 'deploy', 'domain' => $s['domain'], 'id' => $d['id'] ] ) ) ?>" style="white-space:nowrap"><i class="fas fa-spinner fa-spin icon-blue"></i>Deploying…</a>
					<?php } else { ?>
						<?= $post_button( [ 'hcpp_action' => 'deploy', 'domain' => $s['domain'], 'from' => 'list' ], 'fa-rocket icon-purple', 'Deploy', '', true ) ?>
					<?php } ?>
				</div>
			</div>
		<?php } ?>
	</div>
	<?php } ?>

	<?php if ( $ok_list && $list['unmanaged'] ) { ?>
	<p class="hint u-mt10"><?= count( $list['unmanaged'] ) ?> other web domain<?= count( $list['unmanaged'] ) === 1 ? ' has' : 's have' ?> no site yet (empty or Hestia's placeholder page) and <?= count( $list['unmanaged'] ) === 1 ? 'is' : 'are' ?> not listed. To put a site on one, use <a href="<?= $h( $self . '&view=new' ) ?>">New Site</a> and choose it under Domain.</p>
	<?php } ?>
</div>
<?php if ( $any_running ) { ?><script>setTimeout(function () { location.reload(); }, 5000);</script><?php } ?>
