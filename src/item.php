<?php
// This program is free software; you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation; either version 2 of the License, or
// (at your option) any later version.

// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.

// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
//
// Purpose: Allows a logged-in user to add, edit, or delete items on their
//          own gift list. Handles image uploads.

require_once(dirname(__FILE__) . "/includes/funcLib.php");
require_once(dirname(__FILE__) . "/includes/MySmarty.class.php");

$smarty = new MySmarty();
$opt = $smarty->opt(); // Get application options from Smarty instance

// Start secure session with proper configuration
startSecureSession($opt);
if (!isset($_SESSION["userid"])) {
	header("Location: " . getFullPath("login.php"));
	exit;
}
else {
	$userid = $_SESSION["userid"]; // Get the logged-in user's ID
}

// for security, let's make sure that if an itemid was passed in, it belongs
// to $userid.  all operations on this page should only be performed by
// the item's owner. This is a security check.
if (isset($_REQUEST["itemid"]) && $_REQUEST["itemid"] != "") {
	try {
		$stmt = $smarty->dbh()->prepare("SELECT * FROM {$opt["table_prefix"]}items WHERE userid = ? AND itemid = ?");
		$stmt->bindParam(1, $userid, PDO::PARAM_INT);
		$stmt->bindValue(2, (int) $_REQUEST["itemid"], PDO::PARAM_INT);
		$stmt->execute();
		if (!$stmt->fetch()) { // If no row is returned, the item doesn't belong to the user
			header("Location: " . getFullPath("index.php?error=" . urlencode("Access denied.")));
			exit;
		}
	}
	catch (PDOException $e) {
		error_log("Item ownership check error: " . $e->getMessage());
		header("Location: " . getFullPath("index.php?error=" . urlencode("Database error occurred.")));
		exit;
	}
}

$action = "";
// GET only loads the add/edit form; everything that changes data must be a
// CSRF-protected POST (handled below).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET["action"])) {
	$action = $_GET["action"];
	if ($action != "add" && $action != "edit") {
		http_response_code(405);
		die("That action must be submitted from the application's own pages.");
	}
}
// Handle POST requests for item modifications (secure)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST["action"])) {
	// Validate CSRF token for all POST actions
	if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
		header("Location: " . getFullPath("index.php?error=" . urlencode("Invalid request. Please try again.")));
		exit;
	}
	
	$action = $_POST["action"];
	// --- Data Validation for Insert/Update Actions ---
	
	if ($action == "insert" || $action == "update") {
		/* validate the data. */
		$description = trim($_POST["description"]);
		$price = str_replace(",","",trim($_POST["price"]));
		$source = trim($_POST["source"]);
		$url = trim($_POST["url"]);
		$category = trim($_POST["category"]);
		$ranking = $_POST["ranking"];
		$comment = $_POST["comment"];
		$quantity = (int) $_POST["quantity"];

		$haserror = false;
		if ($description == "") {
			$haserror = true;
			$description_error = "A description is required.";
		}
		if ($price == "" || !preg_match("/^\d*(\.\d{2})?$/i",$price)) {
			$haserror = true;
			$price_error = "Price format is not valid. Price is required and must be a number, either accurate or approximate. Do not enter the currency symbol.";
		}
		if ($source == "") {
			$haserror = true;
			$source_error = "A source is required (i.e., where it can be purchased).";
		}
		if ($url != "" && !preg_match("/^http(s)?:\/\/([^\/]+)/i",$url)) {
			$haserror = true;
			$url_error = "A well-formed URL is required in the format http://www.somesite.net/somedir/somefile.html.";
		}
		if ($ranking == "") {
			$haserror = true;
			$ranking_error = "A ranking is required.";
		}
		if ($quantity == "" || (int) $quantity < 1) {
			$haserror = true;
			$quantity_error = "A positive quantity is required.";
		}
	}

	// --- Handle Image Upload/Removal ---
	if (isset($haserror) && !$haserror && isset($_POST["image"])) {
		if ($_POST["image"] == "remove" || $_POST["image"] == "replace") {
			deleteImageForItem((int) $_POST["itemid"], $smarty->dbh(), $smarty->opt());
		}
		if ($_POST["image"] == "upload" || $_POST["image"] == "replace") {
			// Validate the uploaded file
			$uploadValidation = validateFileUpload($_FILES["imagefile"]);
			if (!$uploadValidation['valid']) {
				$haserror = true;
				$image_error = $uploadValidation['error'];
			} else {
				// Generate a safe filename
				$image_base_filename = generateSafeFilename($_FILES["imagefile"]["name"]);
				
				// Create uploads directory outside web root if it doesn't exist
				$upload_dir = dirname($_SERVER["SCRIPT_FILENAME"]) . "/" . $opt["image_subdir"];
				if (!is_dir($upload_dir)) {
					if (!mkdir($upload_dir, 0755, true)) {
						$haserror = true;
						$image_error = "Failed to create upload directory.";
					}
				}
				
				if (!$haserror) {
					$image_filename = $upload_dir . "/" . $image_base_filename;
					
					// Move the uploaded file to the secure location
					if (!move_uploaded_file($_FILES["imagefile"]["tmp_name"], $image_filename)) {
						$haserror = true;
						$image_error = "Failed to upload file.";
					}
				}
			}
		}
	}
	
	if ($action == "insert") {
		// --- Handle Insert Item Action ---
		if (!isset($haserror) || !$haserror) {
			try {
				$stmt = $smarty->dbh()->prepare("INSERT INTO {$opt["table_prefix"]}items(userid,description,price,source,category,url,ranking,comment,quantity,image_filename) " .
				    "VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
				$stmt->bindParam(1, $userid, PDO::PARAM_INT);
				$stmt->bindParam(2, $description, PDO::PARAM_STR);
				$stmt->bindParam(3, $price);
				$stmt->bindParam(4, $source, PDO::PARAM_STR);
				$stmt->bindParam(5, $category, PDO::PARAM_INT);
				$stmt->bindParam(6, $url, PDO::PARAM_STR);
				$stmt->bindParam(7, $ranking, PDO::PARAM_INT);
				$stmt->bindParam(8, $comment, PDO::PARAM_STR);
				$stmt->bindParam(9, $quantity, PDO::PARAM_INT);
				
				// Handle image filename - use NULL if not set
				$image_filename_value = isset($image_base_filename) ? $image_base_filename : NULL;
				if (is_null($image_filename_value)) {
					$stmt->bindValue(10, NULL, PDO::PARAM_NULL);
				} else {
					$stmt->bindParam(10, $image_base_filename, PDO::PARAM_STR);
				}
				$stmt->execute();
				
				stampUser($userid, $smarty->dbh(), $smarty->opt());
				processSubscriptions($userid, $action, $description, $smarty->dbh(), $smarty->opt());
				header("Location: " . getFullPath("index.php"));
				exit;
			}
			catch (Exception $e) {
				error_log("Item insert error: " . $e->getMessage());
				throw $e;
			}
		}
	}
	else if ($action == "update") {
		// --- Handle Update Item Action ---
		if (!isset($haserror) || !$haserror) {
			// TODO: if the quantity is updated, send a message to everyone who has an allocation for it.
			$stmt = $smarty->dbh()->prepare("UPDATE {$opt["table_prefix"]}items SET " .
					"description = ?, " .
					"price = ?, " .
					"source = ?, " .
					"category = ?, " .
					"url = ?, " .
					"ranking = ?, " .
					"comment = ?, " . 
					"quantity = ? " .
					(isset($image_base_filename) && $image_base_filename != "" ? ", image_filename = ? " : "") .
					"WHERE itemid = ?");
			$stmt->bindParam(1, $description, PDO::PARAM_STR);
			$stmt->bindParam(2, $price);
		    $stmt->bindParam(3, $source, PDO::PARAM_STR);
		    $stmt->bindParam(4, $category, PDO::PARAM_INT);
		    $stmt->bindParam(5, $url, PDO::PARAM_STR);
		    $stmt->bindParam(6, $ranking, PDO::PARAM_INT);
		    $stmt->bindParam(7, $comment, PDO::PARAM_STR);
		    $stmt->bindParam(8, $quantity, PDO::PARAM_INT);
		    if (isset($image_base_filename) && $image_base_filename != "") {
				$stmt->bindParam(9, $image_base_filename, PDO::PARAM_STR);
				$stmt->bindValue(10, (int) $_REQUEST["itemid"], PDO::PARAM_INT);
			}
			else {
				$stmt->bindValue(9, (int) $_REQUEST["itemid"], PDO::PARAM_INT);
			}
			$stmt->execute();

			stampUser($userid, $smarty->dbh(), $smarty->opt());
			processSubscriptions($userid, $action, $description, $smarty->dbh(), $smarty->opt());
			// Note: $description might not be set if validation failed before this block.
			header("Location: " . getFullPath("index.php"));
			exit;		
			// Note: Execution continues after exit, should be unreachable.
		}
	}
	// --- Handle Unknown Action ---
	else if ($action != "delete") {
		echo "Unknown verb.";
		exit;
	}
}

// --- Handle Delete Item Action (only reachable via the CSRF-checked POST above) ---
if ($action == "delete" && isset($_REQUEST["itemid"])) {
	try {
		$itemid = (int) $_REQUEST["itemid"];
		
		/* find out if this item is bought or reserved. */
		$stmt = $smarty->dbh()->prepare("SELECT a.userid, a.quantity, a.bought, i.description FROM {$opt["table_prefix"]}allocs a LEFT OUTER JOIN {$opt["table_prefix"]}items i ON i.itemid = a.itemid WHERE a.itemid = ?");
		// Fetch allocation details for the item being deleted
		$stmt->bindValue(1, $itemid, PDO::PARAM_INT);
		$stmt->execute();
		$description = ""; // need this outside of the while block.
		while ($row = $stmt->fetch()) {
			$buyerid = $row["userid"];
			$quantity = $row["quantity"];
			$bought = $row["bought"];
			$description = sanitizeOutput($row["description"]);	// need this for descriptions.
			// Send message to users who had allocated this item
			if ($buyerid != null) {
				sendMessage($userid,
					$buyerid,
					"$description that you " . (($bought == 1) ? "bought" : "reserved") . " $quantity of for " . sanitizeOutput($_SESSION["fullname"]) . " has been deleted.  Check your reservation/purchase to ensure it's still needed.",
					$smarty->dbh(),
					$smarty->opt());
			}
		}

		// Delete the associated image file
		deleteImageForItem($itemid, $smarty->dbh(), $smarty->opt());

		// Delete the item record
		$stmt = $smarty->dbh()->prepare("DELETE FROM {$opt["table_prefix"]}items WHERE itemid = ?");
		$stmt->bindValue(1, $itemid, PDO::PARAM_INT);
		$stmt->execute();

		// Clean up any orphaned allocation records
		$stmt = $smarty->dbh()->prepare("DELETE FROM {$opt["table_prefix"]}allocs WHERE itemid = ?");
		$stmt->bindValue(1, $itemid, PDO::PARAM_INT);
		$stmt->execute();
	
		stampUser($userid, $smarty->dbh(), $smarty->opt());
		processSubscriptions($userid, $action, $description, $smarty->dbh(), $smarty->opt());

		header("Location: " . getFullPath("index.php?message=Item+deleted."));
		exit;
	}
	catch (PDOException $e) {
		die("sql exception: " . $e->getMessage());
	}
}

// Handle GET requests for loading forms (edit/add)
if ($action == "edit") {
	// --- Handle Edit Item Action (Fetch Data) ---
	$stmt = $smarty->dbh()->prepare("SELECT description, price, source, category, url, ranking, comment, quantity, image_filename FROM {$opt["table_prefix"]}items WHERE itemid = ?");
	$stmt->bindValue(1, (int) $_REQUEST["itemid"], PDO::PARAM_INT);
	$stmt->execute();

	if ($row = $stmt->fetch()) {
		$description = $row["description"];
		$price = number_format($row["price"],2,".",",");
		$source = $row["source"];
		$url = $row["url"];
		$category = $row["category"];
		$ranking = $row["ranking"];
		$comment = $row["comment"];
		$quantity = (int) $row["quantity"];
		$image_filename = $row["image_filename"];
	}
}
else if ($action == "add") {
	// --- Handle Add Item Action (Initialize Form) ---
	$description = "";
	$price = 0.00;
	$source = "";
	$url = "";
	$category = NULL;
	$ranking = NULL;
	$comment = "";
	$quantity = 1;
	$image_filename = "";
}

$stmt = $smarty->dbh()->prepare("SELECT categoryid, category FROM {$opt["table_prefix"]}categories ORDER BY category");
// Fetch all categories for the dropdown
$stmt->execute();
$categories = array();
while ($row = $stmt->fetch()) {
	$categories[] = $row;
}

$stmt = $smarty->dbh()->prepare("SELECT ranking, title FROM {$opt["table_prefix"]}ranks ORDER BY rankorder");
// Fetch all ranks for the dropdown
$stmt->execute();
$ranks = array();
while ($row = $stmt->fetch()) {
	$ranks[] = $row;
}

$smarty->assign('userid', $userid);
// Assign data and potential errors to Smarty template
$smarty->assign('action', $action);
$smarty->assign('haserror', isset($haserror) ? $haserror : false);

// Generate and assign CSRF token for form protection
$csrf_token = getCSRFToken();
$smarty->assign('csrf_token', $csrf_token);

// Initialize variables with defaults if not already set
if (!isset($description)) $description = "";
if (!isset($category)) $category = NULL;
if (!isset($price)) $price = "";
if (!isset($source)) $source = "";
if (!isset($ranking)) $ranking = NULL;
if (!isset($quantity)) $quantity = "";
if (!isset($url)) $url = "";
if (!isset($image_filename)) $image_filename = "";
if (!isset($comment)) $comment = "";

if (isset($_REQUEST['itemid'])) {
	$smarty->assign('itemid', (int) $_REQUEST['itemid']);
}
$smarty->assign('description', $description);
if (isset($descripton_error)) {
	$smarty->assign('description_error', $description_error);
}
$smarty->assign('category', $category);
if (isset($category_error)) {
	$smarty->assign('category_error', $category_error);
}
$smarty->assign('price', $price);
if (isset($price_error)) {
	$smarty->assign('price_error', $price_error);
}
$smarty->assign('source', $source);
if (isset($source_error)) {
	$smarty->assign('source_error', $source_error);
}
$smarty->assign('ranking', $ranking);
if (isset($ranking_error)) {
	$smarty->assign('ranking_error', $ranking_error);
}
$smarty->assign('quantity', $quantity);
if (isset($quantity_error)) {
	$smarty->assign('quantity_error', $quantity_error);
}
$smarty->assign('url', $url);
if (isset($url_error)) {
	$smarty->assign('url_error', $url_error);
}
$smarty->assign('image_filename', $image_filename);
$smarty->assign('comment', $comment);
$smarty->assign('categories', $categories);
$smarty->assign('ranks', $ranks);

$smarty->display('item.tpl'); // Display the item form template
?>
