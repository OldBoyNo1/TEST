<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'sls_login_slug' );
delete_option( 'sls_redirect_slug' );
delete_transient( 'sls_activated' );
