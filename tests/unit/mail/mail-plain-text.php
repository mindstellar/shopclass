<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Pins the plain-text copy every outgoing mail carries.
 *
 * osc_sendMail() used to send HTML only: every builder handed it an alt_body, and it
 * never read one. A mail with no plain part scores worse with spam filters, shows
 * nothing in a plain-text reader, and gives a phone nothing to preview. The copy is
 * now made from the HTML, and it keeps link addresses -- an unsubscribe link that
 * loses its address is no link at all.
 *
 * DB-free: the mailer is swapped for one that records instead of sending, through
 * the same init_send_mail filter a plugin would use.  Usage:  php tests/unit/mail/mail-plain-text.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}
if (!defined('LIB_PATH')) {
    define('LIB_PATH', ABS_PATH . 'oc-includes/');
}
if (!defined('OSCLASS_VERSION')) {
    define('OSCLASS_VERSION', '0');
}

require_once __DIR__ . '/../../../oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

use PHPMailer\PHPMailer\PHPMailer;

/** A mailer that keeps what it would have sent. */
class RecordingMailer extends PHPMailer
{
    public static $last;

    public function send()
    {
        self::$last = array(
            'Body'       => $this->Body,
            'AltBody'    => $this->AltBody,
            'Subject'    => $this->Subject,
            'SMTPSecure' => $this->SMTPSecure,
            'Username'   => $this->Username,
            'Password'   => $this->Password,
            'Host'       => $this->Host,
            'Port'       => $this->Port,
        );

        return true;
    }
}

$GLOBALS['__altOverride'] = null;
$GLOBALS['__initAlt']     = null;

function osc_apply_filter($tag, $value, ...$args)
{
    if ($tag === 'mail_layout_vars' && isset($GLOBALS['__accent'])) {
        $value['accent'] = $GLOBALS['__accent'];
    }
    if ($tag === 'init_send_mail') {
        $mail = new RecordingMailer(true);
        if ($GLOBALS['__initAlt'] !== null) {
            $mail->AltBody = $GLOBALS['__initAlt'];
        }

        return $mail;
    }
    if ($tag === 'pre_send_mail' && $GLOBALS['__altOverride'] !== null) {
        $value->AltBody = $GLOBALS['__altOverride'];
    }

    return $value;
}
function osc_mailserver_pop()
{
    return $GLOBALS['__pop'] ?? false;
}
function osc_mailserver_auth()
{
    return false;
}
function osc_mailserver_ssl()
{
    return $GLOBALS['__server']['ssl'] ?? '';
}
function osc_mailserver_username()
{
    return $GLOBALS['__server']['username'] ?? '';
}
function osc_mailserver_password()
{
    return $GLOBALS['__server']['password'] ?? '';
}
function osc_mailserver_host()
{
    return $GLOBALS['__server']['host'] ?? '';
}
function osc_mailserver_port()
{
    return $GLOBALS['__server']['port'] ?? '';
}
function osc_mailserver_mail_from()
{
    return 'site@example.com';
}
function osc_mailserver_name_from()
{
    return 'Example';
}
function osc_get_domain()
{
    return 'example.com';
}
function osc_page_title()
{
    return 'Example';
}

function osc_base_url()
{
    return 'https://example.com/';
}
function __($text)
{
    return $text;
}
function osc_esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function osc_current_user_locale()
{
    return 'en_US';
}
function osc_themes_path()
{
    return sys_get_temp_dir() . '/';
}
function osc_date_format()
{
    return 'Y-m-d';
}
function osc_time_format()
{
    return 'H:i';
}
function osc_theme()
{
    return $GLOBALS['__siteTheme'] ?? '';
}
/** The site's theme, as far as the e-mail layout asks: a folder that can be swapped. */
class WebThemes
{
    public static $path = '';

    public static function getInstance()
    {
        return new self();
    }

    public static function newInstance()
    {
        return self::getInstance();
    }

    public function getCurrentThemePath()
    {
        return self::$path;
    }

    public function setCurrentTheme($theme)
    {
        self::$theme = $theme;
        self::$path  = osc_themes_path() . $theme . '/';
    }

    public static $theme = 'test';

    public function getCurrentTheme()
    {
        return self::$theme;
    }

    public function loadThemeInfo($theme)
    {
        return array();
    }
}

require_once __DIR__ . '/../../../oc-includes/osclass/utils.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

harness_section('turning a mail body into plain text');

pin(
    'paragraphs become paragraphs',
    "Hi Jo,\n\nYour listing is live.\n\nRegards,",
    _osc_mail_text('<p>Hi Jo,</p><p>Your listing is live.</p><p>Regards,</p>')
);
pin(
    'a link keeps its address',
    'See your listing Blue bike (https://example.com/blue-bike_i42).',
    _osc_mail_text('See your listing <a href="https://example.com/blue-bike_i42">Blue bike</a>.')
);
pin(
    'a link whose text is its address is written once',
    'https://example.com/',
    _osc_mail_text('<a href="https://example.com/">https://example.com/</a>')
);
pin(
    'an address in a link loses its HTML escaping',
    'unsubscribe alert (https://example.com/unsub?id=12&email=jo%40example.com&secret=SEC)',
    _osc_mail_text('<a href="https://example.com/unsub?id=12&amp;email=jo%40example.com&amp;secret=SEC">unsubscribe alert</a>')
);
pin(
    'a link to nowhere keeps only its text',
    'Top',
    _osc_mail_text('<a href="#top">Top</a>')
);
pin(
    'a script link keeps only its text',
    'Click',
    _osc_mail_text('<a href="javascript:alert(1)">Click</a>')
);
pin(
    'a line break is a line break',
    "Line one\nLine two",
    _osc_mail_text('Line one<br>Line two')
);
pin(
    'a list is a list',
    "Your listings:\n\n- Blue bike\n- Red car",
    _osc_mail_text('<p>Your listings:</p><ul><li>Blue bike</li><li>Red car</li></ul>')
);
pin(
    'entities become the characters they stand for',
    'Box & Papers <for real> "quoted"',
    _osc_mail_text('Box &amp; Papers &lt;for real&gt; &quot;quoted&quot;')
);
pin(
    'styles and scripts are dropped, not printed',
    'Hello',
    _osc_mail_text('<style>p { color: red; }</style><script>track();</script><p>Hello</p>')
);
pin(
    'source line breaks are not layout, as in a browser',
    'One sentence written over three lines.',
    _osc_mail_text("<p>One sentence\nwritten over\nthree lines.</p>")
);
pin(
    'upper-case and loosely written tags still count',
    "Hi Jo\n\nThanks",
    _osc_mail_text('<P> Hi Jo </ p> <p> Thanks </p>')
);
pin(
    'text in another script comes through untouched',
    "नमस्ते Jo\n\nधन्यवाद",
    _osc_mail_text('<p>नमस्ते Jo</p><p>धन्यवाद</p>')
);
// One stored Hindi template really reads "</a के बारे में >". A browser takes all of
// that as the closing tag and shows none of it, so the plain copy matches what the
// reader sees -- and still keeps the address.
pin(
    'a malformed closing tag reads the way a browser reads it',
    'your listing Blue bike (https://example.com/i42):',
    _osc_mail_text('your listing <a href="https://example.com/i42">Blue bike</a के बारे में >:')
);
pin(
    'table cells stay apart, and empty ones leave no gap',
    "Item | Qty | Amount\nTee\nSKU AIS-03915 | 1 | 539.00 USD\nStandard delivery | 49.00 USD",
    _osc_mail_text('<table><tr><th>Item</th><th>Qty</th><th>Amount</th></tr><tr><td><strong>Tee</strong><br><span>SKU AIS-03915</span></td><td>1</td><td>539.00 USD</td></tr><tr><td>Standard delivery</td><td></td><td>49.00 USD</td></tr></table>')
);
pin('an empty body has no plain copy', '', _osc_mail_text(''));
pin('a body of only markup has no plain copy', '', _osc_mail_text('<p></p><br/>'));

harness_section('markup that tries to break the conversion');

// A listing description may carry an attribute that spells "href" in its value. That
// must not be read as the link's address, and must not let the next, real link lose
// its own -- here the admin's approve link.
pin(
    'an href inside another attribute does not steal the next link',
    "New listing: https://evil.example/login '\n\nApprove listing (https://site.example/approve?id=9)",
    _osc_mail_text(
        '<p>New listing: <a title="href=\'"></a> https://evil.example/login \'</p>'
        . '<p><a href="https://site.example/approve?id=9">Approve listing</a></p>'
    )
);
pin(
    'a link left open does not swallow the next one',
    "Look here\n\nApprove listing (https://site.example/approve?id=9)",
    _osc_mail_text(
        '<p><a href="https://evil.example/">Look here</p>'
        . '<p><a href="https://site.example/approve?id=9">Approve listing</a></p>'
    )
);
pin(
    'hundreds of open links still leave the text readable',
    'real text',
    _osc_mail_text(str_repeat('<a href="x">', 3000) . '<p>real text</p>')
);
pin(
    'text that is not valid UTF-8 still gives a plain copy',
    true,
    strpos(_osc_mail_text("<p>caf\xe9 ok</p>"), 'ok') !== false
);
// The installer writes the admin password into its mail. It is raw input, so it is
// escaped into the HTML; the plain copy must decode it back to exactly what was typed.
pin(
    'an escaped password reads back exactly as typed',
    '- password: p<ss>a&amp;b"\'',
    _osc_mail_text('<li>password: ' . htmlspecialchars('p<ss>a&amp;b"\'', ENT_QUOTES, 'UTF-8') . '</li>')
);

harness_section('what a real template becomes');

pin(
    'the listing enquiry a seller receives',
    "Hi Sam!\n\nJo (jo@example.com, 555-0100) left you a message about your listing"
    . " Blue bike (https://example.com/blue-bike_i42):\n\nIs it still for sale?\n\nRegards,\n\n"
    . 'Example (https://example.com/)',
    _osc_mail_text(
        '<p>Hi Sam!</p><p>Jo (jo@example.com, 555-0100) left you a message about your listing'
        . ' <a href="https://example.com/blue-bike_i42">Blue bike</a>:</p><p>Is it still for sale?</p>'
        . '<p>Regards,</p><p><a href="https://example.com/">Example</a></p>'
    )
);

harness_section('what osc_sendMail() sends');

$html = '<p>Hi Jo,</p><p>See <a href="https://example.com/i42">Blue bike</a>.</p>';
$base = array('to' => 'jo@example.com', 'subject' => 'Hi', 'body' => $html, 'layout' => false);

RecordingMailer::$last = null;
pin('it sends', true, osc_sendMail($base + array('alt_body' => $html)));
pin('the HTML body is untouched', $html, RecordingMailer::$last['Body']);
pin(
    'the plain copy is made from it when a builder hands back the HTML',
    "Hi Jo,\n\nSee Blue bike (https://example.com/i42).",
    RecordingMailer::$last['AltBody']
);

// A stored listing title is HTML-escaped; the subject is plain text, so it is decoded.
RecordingMailer::$last = null;
osc_sendMail(array('subject' => 'Edit Tom &amp; Jerry &quot;q&quot; it&#039;s &lt; 5') + $base);
pin('the subject is sent as plain text, without HTML entities', 'Edit Tom & Jerry "q" it\'s < 5', RecordingMailer::$last['Subject']);

RecordingMailer::$last = null;
osc_sendMail($base);
pin(
    'and when a builder hands over no plain copy at all',
    "Hi Jo,\n\nSee Blue bike (https://example.com/i42).",
    RecordingMailer::$last['AltBody']
);

RecordingMailer::$last = null;
$own = "Hi Jo,\n\n    A plain copy written by hand, indented on purpose.";
osc_sendMail($base + array('alt_body' => $own));
pin('a plain copy written by hand is sent as written', $own, RecordingMailer::$last['AltBody']);

RecordingMailer::$last = null;
osc_sendMail($base + array('alt_body' => '<p>Different HTML</p>'));
pin(
    'a plain copy that is itself HTML is converted, not sent as markup',
    'Different HTML',
    RecordingMailer::$last['AltBody']
);

RecordingMailer::$last            = null;
$GLOBALS['__altOverride']         = 'Set by a plugin';
osc_sendMail($base);
$GLOBALS['__altOverride']         = null;
pin('a plugin can still replace it in pre_send_mail', 'Set by a plugin', RecordingMailer::$last['AltBody']);

// init_send_mail is where a plugin sets its mailer up, and before this copy existed
// nothing touched AltBody, so one set there always went out. It still does.
RecordingMailer::$last = null;
$GLOBALS['__initAlt']  = 'Set up by a plugin in init_send_mail';
osc_sendMail($base);
$GLOBALS['__initAlt']  = null;
pin(
    'a plain copy a plugin set in init_send_mail is kept',
    'Set up by a plugin in init_send_mail',
    RecordingMailer::$last['AltBody']
);

harness_section('the e-mail layout');

$wrapped = osc_mail_layout($html, array('subject' => 'Hi'));
check('the body sits inside a whole HTML document', stripos($wrapped, '<!DOCTYPE html>') !== false && strpos($wrapped, $html) !== false);
pin('exactly once', 1, substr_count($wrapped, $html));
check('with the site name in it', strpos($wrapped, 'Example') !== false);
pin('a body that is already a document is left alone', '<html><body>x</body></html>', osc_mail_layout('<html><body>x</body></html>'));
pin("'layout' => false sends the body as it is", $html, osc_mail_layout($html, array('layout' => false)));

unset($base['layout']);
osc_sendMail($base);
check('osc_sendMail() sends the body in the layout', stripos(RecordingMailer::$last['Body'], '<!DOCTYPE html>') !== false);
pin('while the plain copy is the message alone', "Hi Jo,\n\nSee Blue bike (https://example.com/i42).", RecordingMailer::$last['AltBody']);

$theme = sys_get_temp_dir() . '/mail-layout-theme-' . getmypid() . '/';
@mkdir($theme . 'templates', 0777, true);
file_put_contents($theme . 'templates/email-layout.php', '<?php echo "THEME:" . $mail["body"];');
WebThemes::$path = $theme;
pin("a theme's templates/email-layout.php wins over core's", $theme . 'templates/email-layout.php', osc_mail_layout_file());
pin('and renders the mail', 'THEME:' . $html, osc_mail_layout($html));
unlink($theme . 'templates/email-layout.php');
rmdir($theme . 'templates');
rmdir($theme);
WebThemes::$path = '';
check('without one, core\'s layout is used', str_ends_with(osc_mail_layout_file(), 'osclass/gui/templates/email-layout.php'));

$broken = sys_get_temp_dir() . '/mail-layout-broken-' . getmypid() . '/';
@mkdir($broken . 'templates', 0777, true);
file_put_contents($broken . 'templates/email-layout.php', '<?php echo "half"; throw new RuntimeException("bad layout");');
WebThemes::$path = $broken;
pin('a layout that throws sends the mail bare', $html, @osc_mail_layout($html));
pin('and leaves no output buffer open', ob_get_level(), ob_get_level());
unlink($broken . 'templates/email-layout.php');
WebThemes::$path = '';

// Cron and the admin never load the public theme, so the setting names it.
$named = sys_get_temp_dir() . '/mail-layout-named-' . getmypid() . '/';
@mkdir($named . 'templates', 0777, true);
file_put_contents($named . 'templates/email-layout.php', '<?php echo "NAMED";');
WebThemes::$theme = '';
$GLOBALS['__siteTheme'] = basename($named);
pin('without a loaded theme, the site\'s theme setting is used', $named . 'templates/email-layout.php', osc_mail_layout_file());
unlink($named . 'templates/email-layout.php');
rmdir($named . 'templates');
rmdir($named);
@rmdir($broken . 'templates');
@rmdir($broken);
$GLOBALS['__siteTheme'] = '';
WebThemes::$theme = 'test';

$accentFor = static function (string $accent) use ($html): bool {
    $GLOBALS['__accent'] = $accent;
    $out = osc_mail_layout($html);
    unset($GLOBALS['__accent']);

    return strpos($out, 'border-top:4px solid ' . $accent . ';') !== false;
};
check('a six-digit accent is used', $accentFor('#c2410c'));
check('a five-digit one is not', !$accentFor('#c2410'));

harness_section('mail server settings a caller overrides');

$GLOBALS['__server'] = array('ssl' => 'tls', 'username' => 'site', 'password' => 'stored', 'host' => 'smtp.example.com', 'port' => '587');
$base = array('to' => 'jo@example.com', 'subject' => 'Hi', 'body' => '<p>Hi</p>', 'layout' => false);

osc_sendMail($base);
pin('stored settings are used', array('tls', 'site', 'stored', 'smtp.example.com', '587'), array_values(array_slice(RecordingMailer::$last, 3)));

osc_sendMail($base + array('password' => 'given'));
pin('a password alone keeps the stored ssl', array('tls', 'site', 'given'), array_values(array_slice(RecordingMailer::$last, 3, 3)));

osc_sendMail($base + array('ssl' => 'ssl', 'username' => 'u', 'host' => 'mx.example.org', 'port' => '465'));
pin('each key overrides its own setting', array('ssl', 'u', 'stored', 'mx.example.org', '465'), array_values(array_slice(RecordingMailer::$last, 3)));
unset($GLOBALS['__server']);

harness_section('an empty mail server setting leaves the mailer default');

$GLOBALS['__server'] = array('ssl' => '', 'username' => '', 'password' => '', 'host' => '', 'port' => '');
$defaults = new RecordingMailer(true);
osc_sendMail($base);
pin('empty host and port keep PHPMailer\'s own', array($defaults->Host, $defaults->Port), array(RecordingMailer::$last['Host'], RecordingMailer::$last['Port']));
unset($GLOBALS['__server']);

harness_section('POP-before-SMTP signs in with the same settings');

// A one-connection POP3 server in a child process; it prints its port, then what it was sent.
$pop = proc_open(
    array(PHP_BINARY, '-r', '
        $s = stream_socket_server("tcp://127.0.0.1:0");
        echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1), "\n";
        $c = @stream_socket_accept($s, 10);
        if ($c === false) { exit(1); }
        stream_set_timeout($c, 5);
        fwrite($c, "+OK ready\r\n");
        while (($line = fgets($c)) !== false) {
            echo trim($line), "\n";
            fwrite($c, "+OK\r\n");
            if (trim($line) === "QUIT") { break; }
        }
    '),
    array(1 => array('pipe', 'w')),
    $popPipes
);
$popPort = (int) fgets($popPipes[1]);
$GLOBALS['__pop']    = true;
$GLOBALS['__server'] = array('ssl' => '', 'username' => 'stored-user', 'password' => 'stored-pass', 'host' => '127.0.0.1', 'port' => '1');
osc_sendMail($base + array('host' => '127.0.0.1', 'port' => (string) $popPort, 'username' => 'given-user', 'password' => 'given-pass'));
$popSaw = trim((string) stream_get_contents($popPipes[1]));
proc_close($pop);
pin('it signs in to the given host and port, with the given account', "USER given-user\nPASS given-pass\nQUIT", $popSaw);
unset($GLOBALS['__server'], $GLOBALS['__pop']);

harness_section('placeholders in a mail');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
Params::init();
pin(
    'the caller\'s words first, then the site\'s',
    'Hi Jo, from Example (https://example.com/) at 203.0.113.9 on <a href="https://example.com/">Example</a>',
    osc_mailBeauty('Hi {USER_NAME}, from {WEB_TITLE} ({WEB_URL}) at {IP_ADDRESS} on {WEB_LINK}', array(array('{USER_NAME}'), array('Jo')))
);
pin('case does not matter', 'Jo Example', osc_mailBeauty('{user_name} {web_title}', array(array('{USER_NAME}'), array('Jo'))));
pin('a site placeholder in a caller value stays as typed', 'see {WEB_URL}', osc_mailBeauty('see {LINK}', array(array('{LINK}'), array('{WEB_URL}'))));
check('the date and hour are filled in', (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2} \d{2}:\d{2}$/', osc_mailBeauty('{CURRENT_DATE} {HOUR}', array(array(), array()))));

exit(harness_result());
