<?php

declare(strict_types=1);

/*
 * Save the plugin's settings through Joomla's own administrator form, for
 * verify.sh, and print what Joomla answered.
 *
 * This drives the real form the way a browser does: sign in, open the plugin
 * in com_plugins, send back every field the page holds with the "Self-hosted
 * server" field changed, and press Save (task plugin.apply). So the field's
 * filter, its validation rule (src/Rule/ServerRule.php, found through
 * `addruleprefix`) and its error message all run inside Joomla, not in a copy
 * of them.
 *
 *   php scripts/form-check.php <site-url> <username> <password> <extension-id> <server-value>
 *
 * Prints one JSON object: {"errors": [...], "messages": [...]}. The caller
 * reads the stored params from the database to see what was saved.
 *
 * ⚠️ Joomla 4 and later send the page's messages as JSON in the
 * `joomla-script-options` block and draw them with JavaScript, so they are
 * read from that JSON rather than from the HTML.
 */

if ($argc !== 6) {
    fwrite(STDERR, "usage: form-check.php <site-url> <username> <password> <extension-id> <server-value>\n");
    exit(2);
}

[, $site, $username, $password, $extensionId, $server] = $argv;

$admin = rtrim($site, '/') . '/administrator/index.php';
$jar   = tempnam(sys_get_temp_dir(), 'pulse-joomla-jar-');

register_shutdown_function(static function () use ($jar): void {
    @unlink($jar);
});

function request(string $url, string $jar, ?array $post = null): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_TIMEOUT        => 60,
    ]);

    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $body = curl_exec($ch);

    if ($body === false) {
        fwrite(STDERR, 'REFUSING: request failed: ' . curl_error($ch) . "\n");
        exit(1);
    }

    return (string) $body;
}

/**
 * Every value the form would send: inputs, checked boxes and radios, the
 * selected option of each select, and textareas.
 *
 * @return array<string, string>  name => value, in document order
 */
function formFields(string $html, string $xpathToForm): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp    = new DOMXPath($doc);
    $forms = $xp->query($xpathToForm);

    if ($forms === false || $forms->length === 0) {
        fwrite(STDERR, "REFUSING: no form matches $xpathToForm\n");
        exit(1);
    }

    $form   = $forms->item(0);
    $fields = [];

    foreach ($xp->query('.//input[@name]', $form) as $input) {
        $type = strtolower($input->getAttribute('type'));

        if (\in_array($type, ['submit', 'button', 'image', 'file'], true)) {
            continue;
        }

        if (\in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked')) {
            continue;
        }

        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    foreach ($xp->query('.//select[@name]', $form) as $select) {
        $selected                              = $xp->query('.//option[@selected]', $select);
        $option                                = $selected->length > 0 ? $selected->item(0) : $xp->query('.//option', $select)->item(0);
        $fields[$select->getAttribute('name')] = $option ? $option->getAttribute('value') : '';
    }

    foreach ($xp->query('.//textarea[@name]', $form) as $textarea) {
        $fields[$textarea->getAttribute('name')] = $textarea->textContent;
    }

    return $fields;
}

/**
 * The messages Joomla queued for this page, as {type: [text, ...]}.
 *
 * @return array<string, string[]>
 */
function messages(string $html): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp  = new DOMXPath($doc);
    $out = [];

    foreach ($xp->query('//script[@type="application/json"][contains(@class, "joomla-script-options")]') as $script) {
        $options = json_decode($script->textContent, true);

        foreach ($options['joomla.messages'] ?? [] as $group) {
            foreach ($group as $type => $texts) {
                foreach ((array) $texts as $text) {
                    $out[$type][] = html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8');
                }
            }
        }
    }

    return $out;
}

// ── Sign in ─────────────────────────────────────────────────────────────────
$login             = formFields(request($admin, $jar), '//form[@id="form-login"]');
$login['username'] = $username;
$login['passwd']   = $password;
$afterLogin        = request($admin, $jar, $login);

if (str_contains($afterLogin, 'id="form-login"')) {
    fwrite(STDERR, "REFUSING: the administrator sign-in did not succeed\n");
    fwrite(STDERR, json_encode(messages($afterLogin)) . "\n");
    exit(1);
}

// ── Open the plugin and save it with the new server value ─────────────────
$edit   = request($admin . '?option=com_plugins&task=plugin.edit&extension_id=' . rawurlencode($extensionId), $jar);
$fields = formFields($edit, '//form[@name="adminForm"]');

if (!\array_key_exists('jform[params][server]', $fields)) {
    fwrite(STDERR, "REFUSING: the plugin form has no jform[params][server] field\n");
    exit(1);
}

$fields['jform[params][server]'] = $server;
$fields['task']                  = 'plugin.apply';

$saved = request($admin . '?option=com_plugins&layout=edit&extension_id=' . rawurlencode($extensionId), $jar, $fields);
$all   = messages($saved);

// Release the item again, so the next save does not find it checked out.
$after         = formFields($saved, '//form[@name="adminForm"]');
$after['task'] = 'plugin.cancel';
request($admin . '?option=com_plugins&layout=edit&extension_id=' . rawurlencode($extensionId), $jar, $after);

echo json_encode([
    'errors'   => array_values(array_merge($all['error'] ?? [], $all['danger'] ?? [], $all['warning'] ?? [])),
    'messages' => array_values(array_merge($all['message'] ?? [], $all['success'] ?? [])),
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
