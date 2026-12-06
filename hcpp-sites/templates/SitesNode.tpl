#=========================================================================#
# HestiaCP Sites plugin: proxies the whole domain to the site's Node      #
# server. The "location /" block lives in nginx.conf_sites, written by    #
# the plugin. Choose this template from the Sites page, not by hand.      #
#=========================================================================#

server {
	listen      %ip%:%proxy_port%;
	server_name %domain_idn% %alias_idn%;
	error_log   /var/log/%web_system%/domains/%domain%.error.log error;

	include %home%/%user%/conf/web/%domain%/nginx.forcessl.conf*;

	location ~ /\.(?!well-known\/|file) {
		deny all;
		return 404;
	}

	location /error/ {
		alias %home%/%user%/web/%domain%/document_errors/;
	}

	location @fallback {
		proxy_pass http://%ip%:%web_port%;
	}

	include %home%/%user%/conf/web/%domain%/nginx.conf_*;
}
