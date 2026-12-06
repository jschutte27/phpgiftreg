<?php

require_once(dirname(__FILE__) . "/../vendor/autoload.php");
require_once(dirname(__FILE__) . "/config.php");
require_once(dirname(__FILE__) . "/funcLib.php");

use Smarty\Smarty;

class MySmarty extends Smarty {
	public function __construct() {
		parent::__construct();

		date_default_timezone_set("GMT+0");

		// HTML-escape every {$variable} by default. Templates that must emit
		// trusted markup (e.g. admin-defined rank HTML) opt out with `nofilter`.
		$this->escape_html = true;

		// Register the getFullPath function as a Smarty modifier/function
		$this->registerPlugin('function', 'getFullPath', [$this, 'getFullPathPlugin']);
	}

	public function dbh() {
		$opt = $this->opt();
		return new PDO(
			$opt["pdo_connection_string"],
			$opt["pdo_username"],
			$opt["pdo_password"]);
	}

	public function opt() {
		static $opt;
		if (!isset($opt)) {
			$opt = getGlobalOptions();
		}
		return $opt;
	}

	public function display($template = NULL, $cache_id = NULL, $compile_id = NULL, $parent = NULL) {
		parent::assign('isadmin', isset($_SESSION['admin']) ? $_SESSION['admin'] : false);
		parent::assign('opt', $this->opt());
		parent::assign('app_version', GIFTREG_VERSION);
		// Every page gets the session's CSRF token for its forms and POST links.
		parent::assign('csrf_token', getCSRFToken());
		parent::display($template, $cache_id, $compile_id);
	}

	/**
	 * Smarty plugin wrapper for getFullPath function
	 */
	public function getFullPathPlugin($params, $smarty) {
		if (!isset($params['url'])) {
			trigger_error("getFullPath: missing 'url' parameter", E_USER_WARNING);
			return '';
		}
		return getFullPath($params['url']);
	}
}
?>
