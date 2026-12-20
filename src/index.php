<?php

/**
 * This is the index file of the Itsblue ldandingpage
 * 
 * PHP Version 8.5
 * 
 * @category Utilities
 * @package  Landingpage
 * @author   Dorian Zedler <dorian@itsblue.de>
 * @license  GNU AGPL V3
 * @link     github.com/itsblue/landingpage
 */

// Translatable strings
$translations = [];

define('L_EXEC', true);

require __DIR__ . '/../vendor/autoload.php';

require_once './configManager.php';

// Remember to also change path in cli.php
$configManager = new LandingpageConfigManager("/data/config.yaml");
$config = $configManager->load();

include './translations/' . $config['server']['language'] . '.php';
if (file_exists('/data/translations/' . $config['server']['language'] . '.php'))
  include '/data/translations/' . $config['server']['language'] . '.php';

// apply transltion overrides
$config['translations'] = array_replace_recursive($translations, $config['translationOverrides']);

if (file_exists('/data/themes/' . $config['server']['theme'] . '.php'))
  require_once '/data/themes/' . $config['server']['theme'] . '.php';
else
  require_once './themes/' . $config['server']['theme'] . '.php';

require_once './ldap.php';
require_once './forwardAuth.php';

class ItsblueUserLandingPage
{

  private $_path;
  private $_basepath;
  private $_loginEnabled;
  private $_ldapEnabled;
  private $_forwardAuthEnabled;
  private $_translations;
  private $_jitsiConfig;
  private $_serverConfig;
  private $_downloads;
  private $_pages = [];

  private $_ldap;
  private $_forwardAuth;
  private $_theme;

  public function __construct($config)
  {
    $this->_ldapEnabled = $config['ldap']['enable'];
    $this->_forwardAuthEnabled = $config['forwardAuth']['enable'];
    if ($this->_forwardAuthEnabled && !$this->_ldapEnabled) {
      throw new RuntimeException('forwardAuth.enable requires ldap.enable to be true.');
    }

    $this->_loginEnabled = $this->_ldapEnabled;
    $this->_translations = $config['translations'];
    $this->_jitsiConfig = $config['jitsi'];
    $this->_serverConfig = $config['server'];
    $this->_downloads = $config['downloads'];

    session_start();
    $this->_createCsrfTokenIfNotExists();

    $this->_ldap = new LandingpageLdapAuthenticator($config['ldap']);
    $this->_forwardAuth = new LandingpageForwardAuth();

    if ($this->_forwardAuthEnabled) {
      $this->_syncForwardAuthSession();
    }

    $this->_calculateBasepath();
    $this->_updatePermissions();
    $this->_pages = $this->_filterPages($config['pages']);

    $config['theme']['basepath'] = $this->_basepath;
    $config['theme']['pages'] = $this->_pages;
    $config['theme']['loginEnabled'] = $this->_loginEnabled;

    $this->_theme = new LandingpageTheme($config['theme'], $this->_filterLinks($config['links']), $this->_translations);

    $this->_processRequest();
  }

  private function _processRequest()
  {
    $this->_checkPagePermissions();

    if ($this->_path === '/pages' || $this->_stringStartsWith($this->_path, '/pages/')) {
      $slug = rawurldecode(substr($this->_path, 7));
      if (!isset($this->_pages[$slug])) {
        http_response_code(404);
        return;
      }

      $file = '/data/pages/' . $slug . '.md';
      $markdown = is_file($file) && !is_link($file) ? file_get_contents($file) : false;
      if ($markdown === false) {
        http_response_code(404);
        return;
      }

      $html = (new Parsedown())->setSafeMode(true)->text($markdown);
      $this->_theme->printPage('pages', $slug, $html);
      unset($_SESSION['lastResult'], $_SESSION['generateJitsiLinkLink']);
      return;
    }

    if ($this->_stringEndsWith($this->_path, "submit")) {
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $this->_redirect('/');
      }

      $this->_checkCsrfToken();

      switch ($this->_path) {
        case '/login/submit':
          $this->_handleLoginSubmit();
          break;

        case '/logout/submit':
          $this->_handleLogoutSubmit();
          break;

        case '/changePassword/submit':
          $this->_handlePasswordChangeSubmit();
          break;

        case '/changeEmail/submit':
          $this->_handleEmailChangeSubmit();
          break;

        case '/generateJitsiLink/submit':
          $this->_handleGenerateJitsiLinkSubmit();
          break;

        default:
          $this->_redirect("/");
          break;
      }
    } else {
      if ($this->_path === '/logout') {
        $this->_redirect('/');
      } else if ($this->_stringStartsWith($this->_path, '/dl')) {
        $fileId = explode('/', ltrim($this->_path, '/'), 2)[1];

        if ($fileId === "" || !isset($fileId)) {
          $this->_redirect('/');
        }

        $this->_sendFile($fileId);
      }

      $this->_theme->printPage(str_replace("/", "", $this->_path));
      unset($_SESSION['generateJitsiLinkLink']);
    }

    unset($_SESSION['lastResult']);
  }

  private function _calculateBasepath()
  {
    $this->_basepath = str_replace(basename($_SERVER["SCRIPT_NAME"]), '', $_SERVER['SCRIPT_NAME']);
    $this->_basepath = rtrim($this->_basepath, "/ ");

    if (($this->_basepath !== '' && strpos($_SERVER['REQUEST_URI'], $this->_basepath) === false) || $_SERVER['REQUEST_URI'] === $this->_basepath)
      $this->_path = "/";
    else
      $this->_path = str_replace($this->_basepath, "", parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));
  }

  private function _redirect($path)
  {
    header('Location: ' . $this->_basepath . $path);
    die();
  }

  // -----------------------
  // - Permission handlers -
  // -----------------------

  private function _updatePermissions()
  {
    $_SESSION['permissions'][''] = false;
    $_SESSION['permissions']['dl'] = true;
    $_SESSION['permissions']['login'] = $this->_ldapEnabled && !$this->_forwardAuthEnabled && !$this->_isUserAuthenticated();
    $_SESSION['permissions']['logout'] = $this->_loginEnabled && !$this->_forwardAuthEnabled && $this->_isUserAuthenticated();
    $_SESSION['permissions']['links'] =
      !$this->_loginEnabled
      || ($this->_isUserAuthenticated() && !($_SESSION['auth']['firstPasswordIsStillActive'] || $_SESSION['auth']['firstEmailIsStillActive']))
      || (!$this->_isUserAuthenticated() && $this->_serverConfig['publicAccessToLinks']);

    $_SESSION['permissions']['pages'] = $_SESSION['permissions']['links'];

    $_SESSION['permissions']['changePassword'] =
      $this->_ldapEnabled
      && isset($_SESSION['auth']['userDN'])
      && $this->_isUserAuthenticated()
      && !(!$_SESSION['auth']['firstPasswordIsStillActive'] && $_SESSION['auth']['firstEmailIsStillActive']);

    $_SESSION['permissions']['changeEmail'] =
      $this->_ldapEnabled
      && isset($_SESSION['auth']['userDN'])
      && $this->_isUserAuthenticated()
      && !($_SESSION['auth']['firstPasswordIsStillActive']);

    $_SESSION['permissions']['generateJitsiLink'] =
      ($this->_isUserAuthenticated() || !$this->_loginEnabled)
      && $this->_jitsiConfig['enable']
      && $this->_isUserPartOfGroups($this->_jitsiConfig['limitToGroups'])
      && !($_SESSION['auth']['firstPasswordIsStillActive'] || $_SESSION['auth']['firstEmailIsStillActive']);
  }

  private function _checkPagePermissions()
  {
    $pageRedirectOnInsufficientPermissionsPriority = [
      0 => "links",
      1 => "generateJitsiLink",
      2 => "changePassword",
      3 => "changeEmail",
      4 => "login"
    ];

    $page = explode("/", $this->_path)[1];

    if (!isset($_SESSION['permissions'][$page])) {
      $this->_redirect('/');
    } else if ($_SESSION['permissions'][$page] === false) {
      if (!$this->_isUserAuthenticated()) {
        $_SESSION['lastResult'] = 'loginRequired';
      } else if ($this->_isUserAuthenticated() && !($_SESSION['auth']['firstPasswordIsStillActive'] || $_SESSION['auth']['firstEmailIsStillActive'])) {
        // Do not throw an Error when redirecting to changePassword or changeEmail
        $_SESSION['lastResult'] = 'permissionDenied';
      }

      if ($this->_path === '/' || $this->_path === '') {
        // if the root is opened, do not throw an error!
        unset($_SESSION['lastResult']);
      }

      // redirect to the first page the user has access to
      foreach ($pageRedirectOnInsufficientPermissionsPriority as $page) {
        if ($_SESSION['permissions'][$page])
          $this->_redirect("/" . $page);
      }

      die($this->_translations['results']['noPermissionToAnyPage']);
    }
  }

  private function _filterPages($pages)
  {
    if (!$_SESSION['permissions']['pages'])
      return [];

    $filtered = [];
    $seen = [];
    foreach ($pages as $title => $page) {
      $slug = preg_replace('/\s+/u', '-', mb_strtolower(trim($title)));
      if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/uD', $slug) || !is_array($page))
        continue;

      // Check before filtering so different groups cannot share a file by accident.
      if (isset($seen[$slug]))
        throw new RuntimeException("Duplicate custom page slug: $slug");
      $seen[$slug] = true;

      if ($this->_meetsGroupLimit($page)) {
        $page['title'] = (string)$title;
        $filtered[$slug] = $page;
      }
    }

    return $filtered;
  }

  private function _meetsGroupLimit($entry)
  {
    return !$this->_loginEnabled || empty($entry['limitToGroups'])
      || $this->_isUserPartOfGroups($entry['limitToGroups']);
  }

  private function _filterLinks($links)
  {
    if (!$this->_loginEnabled)
      return $links;

    $filteredLinks = [];

    foreach ($links as $categoryName => $categoryMeta) {
      foreach ($categoryMeta['links'] as $linkName => $linkMeta) {
        if (!$this->_meetsGroupLimit($linkMeta))
          continue;
        else {
          $filteredLinks[$categoryName]['title'] = $categoryMeta['title'];
          $filteredLinks[$categoryName]['links'][$linkName] = $linkMeta;
        }
      }
    }

    return $filteredLinks;
  }

  private function _checkCsrfToken()
  {
    if (!isset($_SESSION['csrfToken']) || $_SESSION['csrfToken'] !== $_POST['csrfToken']) {
      $_SESSION['lastResult'] = "csrfTokenInvalid";
      $this->_redirect(str_replace("/submit", "", $this->_path));
    }
  }

  private function _createCsrfTokenIfNotExists()
  {
    if (!isset($_SESSION['csrfToken'])) {
      $_SESSION['csrfToken'] = md5(uniqid(rand(), TRUE));
    }
  }

  // -------------------
  // - Submit handlers -
  // -------------------

  private function _handleLoginSubmit()
  {
    if ($this->_ldap->authenticateUser($_POST['username'], $_POST['password'])) {
      $_SESSION['lastResult'] = $this->_ldap->lastResult();

      $this->_redirect('/');
    } else {
      $_SESSION['lastResult'] = $this->_ldap->lastResult();
      $this->_redirect('/login');
    }
  }

  private function _handleLogoutSubmit()
  {
    $this->_ldap->logoutUser();

    if (!$this->_serverConfig['publicAccessToLinks'])
      $this->_redirect('/login');
    else
      $this->_redirect('/');
  }

  private function _handlePasswordChangeSubmit()
  {
    $oldPassword = $_POST['oldPassword'];
    $newPassword = $_POST['newPassword'];
    $newPasswordRepeat = $_POST['newPasswordRepeat'];

    if ($newPassword !== $newPasswordRepeat) {
      $_SESSION['lastResult'] = 'newPasswordAndRepeatDidNotMatch';
      $this->_redirect('/changePassword');
    }

    $this->_ldap->changeUserPassword($oldPassword, $newPassword);
    $_SESSION['lastResult'] = $this->_ldap->lastResult();
    $this->_redirect('/changePassword');
  }

  private function _handleEmailChangeSubmit()
  {
    if (!isset($_POST['email']))
      $this->_redirect('/');

    $redirectToHome = $_SESSION['auth']['firstEmailIsStillActive'];

    if ($this->_ldap->changeUserEmail($_POST['email']) && $redirectToHome) {
      $_SESSION['lastResult'] = $this->_ldap->lastResult();
      $this->_redirect('/');
    } else {
      $_SESSION['lastResult'] = $this->_ldap->lastResult();
      $this->_redirect('/changeEmail');
    }
  }

  private function _handleGenerateJitsiLinkSubmit()
  {
    if (!isset($_POST['room']) || $_POST['room'] == '') {
      $_SESSION['lastResult'] = 'generateJitsiLinkRoomMustNotBeEmpty';
      $this->_redirect('/generateJitsiLink');
    }

    // Create token header as a JSON string
    $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);

    // Create token payload as a JSON string
    $payload = json_encode([
      'iss' => $this->_jitsiConfig['applicationId'],
      'sub' => $this->_jitsiConfig['applicationId'],
      'iat' => time(),
      'nbf' => time(),
      'exp' => time() + 3600,
      'aud' => $this->_jitsiConfig['applicationId'],
      'room' => $_POST['room'],
      'context' => [
        'user' => [
          'name' => $_SESSION['auth']['displayName']
        ]
      ]
    ]);

    // Encode Header to Base64Url String
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));

    // Encode Payload to Base64Url String
    $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));

    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $this->_jitsiConfig['applicationSecret'], true);
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    $jwt = $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;

    if (!$this->_stringEndsWith($this->_jitsiConfig['host'], '/'))
      $this->_jitsiConfig['host'] .= '/';

    $_SESSION['generateJitsiLinkLink'] = $this->_jitsiConfig['host'] . $_POST['room'] . "?jwt=" . $jwt;
    $_SESSION['lastResult'] = 'generateJitsiLinkSuccessfull';
    $this->_redirect('/generateJitsiLink');
  }

  private function _sendFile($fileId)
  {
    if (array_key_exists($fileId, $this->_downloads)) {
      $filePath = $this->_downloads[$fileId]['path'];
      header('Content-type: ' . $this->_downloads[$fileId]['content-type']);
      header("Content-Disposition: attachment; filename=\"" . $this->_downloads[$fileId]['downloadName'] . "\"");
      http_response_code(200);
      readfile($filePath);
    } else {
      http_response_code(404);
    }

    die();
  }

  // ----------------------------
  // - General helper functions -
  // ----------------------------

  private function _isUserAuthenticated()
  {
    $authenticated =
      isset($_SESSION['auth'])
      && isset($_SESSION['auth']['loggedIn'])
      && $_SESSION['auth']['loggedIn'] === true
      && isset($_SESSION['auth']['userDN']);

    if (!$authenticated && isset($_SESSION['auth'])) {
      unset($_SESSION['auth']);
    }

    return $authenticated;
  }

  // checks if user is part of at least one of the given groups
  private function _isUserPartOfGroups($groups)
  {
    if (!isset($_SESSION['auth']) || !isset($_SESSION['auth']['groups']))
      return false;

    if (is_array($groups)) {
      if (count($groups) <= 0) {
        return true;
      } else {
        foreach ($groups as $group) {
          if (array_key_exists(strtolower($group), $_SESSION['auth']['groups']))
            return true;
        }
        return false;
      }
    } else {
      if (!isset($groups)) {
        return true;
      } else {
        return array_key_exists(strtolower($groups), $_SESSION['auth']['groups']);
      }
    }
  }

  private function _syncForwardAuthSession()
  {
    $username = $this->_forwardAuth->usernameFromServer($_SERVER);
    if ($username === null) {
      unset($_SESSION['auth']);
      http_response_code(401);
      die('Missing trusted forward-auth identity headers.');
    }

    $currentAuth = $_SESSION['auth'] ?? [];
    $sameUser =
      isset($currentAuth['provider'], $currentAuth['userName'])
      && $currentAuth['provider'] === 'forwardAuth'
      && strcasecmp($currentAuth['userName'], $username) === 0;

    if (!$sameUser || !isset($currentAuth['userDN'])) {
      $user = $this->_ldap->findUser($username);
      if (!$user['success']) {
        unset($_SESSION['auth']);
        http_response_code(403);
        die('The authenticated account is not available in LDAP.');
      }

      $userEntry = $user['userEntry'];
      $firstPasswordIsStillActive = $this->_ldap->checkIfFirstPasswordIsStillActive($userEntry);
      $this->_ldap->initSession($userEntry, $firstPasswordIsStillActive);
    }

    $_SESSION['auth']['provider'] = 'forwardAuth';
  }

  private function _stringStartsWith($haystack, $needle)
  {
    $length = strlen($needle);
    return substr($haystack, 0, $length) === $needle;
  }

  private function _stringEndsWith($haystack, $needle)
  {
    $length = strlen($needle);
    if (!$length) {
      return true;
    }
    return substr($haystack, -$length) === $needle;
  }
}

new ItsblueUserLandingPage($config);
die();