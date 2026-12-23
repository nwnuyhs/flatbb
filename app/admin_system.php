<?php
/**
 * Admin: plugins, layout (regions + custom HTML blocks), scheduled jobs, tools.
 */

function admin_page_plugins(): never
{
    $list_url = admin_url('plugins');
    if (is_post()) {
        check_csrf();
        if (post_str('do', 10) !== '') plugin_secret_action(get_str('settings', 40)); // Remove / Undo on a saved key
        $action = post_str('action', 20);
        $id = post_str('id', 40);
        try {
            switch ($action) {
                case 'sync': $n = count(plugin_sync()); flash(t('%d plugins registered.', $n)); break;
                case 'upload':
                    $f = $_FILES['zip'] ?? null;
                    if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) fail(t('Choose a plugin zip file.'), admin_url('plugins', ['upload' => 1]));
                    if ((int)$f['size'] > 20 * 1048576) fail(t('The package is larger than 20 MB.'), admin_url('plugins', ['upload' => 1]));
                    $known = plugins();
                    $pid = plugin_install_zip((string)$f['tmp_name']);
                    admin_log('plugin.upload', $pid, (string)$f['name']);
                    if (isset($known[$pid])) flash(t('%s updated.', $pid)); // an update keeps the plugin's on/off state
                    else { // a new plugin is switched on right away; a plugin that will not enable stays off and says why
                        try { plugin_enable($pid); flash(t('%s installed and enabled.', $pid)); }
                        catch (Throwable $e) { flash(t('%s installed, but it could not be enabled: %s', $pid, $e->getMessage()), 'error'); }
                    }
                    break;
                case 'enable': plugin_enable($id); admin_log('plugin.enable', $id); flash(t('Plugin enabled.')); break;
                case 'disable': plugin_disable($id); admin_log('plugin.disable', $id); flash(t('Plugin disabled.')); break;
                case 'uninstall': plugin_uninstall($id); admin_log('plugin.uninstall', $id); flash(t('Plugin uninstalled. Its files are still in plugins/%s.', $id)); break;
                case 'delete': plugin_delete_files($id); admin_log('plugin.delete', $id); flash(t('Files removed. The data of %s stays in the database; installing it again brings it back.', $id)); break; // dropping the data is the other button, on purpose
                case 'settings':
                    $post = [];
                    foreach ($_POST as $k => $v) if (str_starts_with((string)$k, 'plugin_')) $post[substr((string)$k, 7)] = $v;
                    plugin_save_settings($id, plugin_settings_from_post($id, $post));
                    fire('plugin.settings_saved', ['id' => $id]);
                    admin_log('plugin.settings', $id);
                    flash(t('Settings saved.'));
                    redirect(admin_url('plugins'));
                default: fail(t('Unknown action.'));
            }
        } catch (Throwable $e) {
            fail(t('Plugin error: %s', $e->getMessage()), $list_url);
        }
        redirect($list_url);
    }
    $rows = [];
    foreach (plugins() as $id => $p) {
        $m = $p['manifest'];
        if (plugin_is_theme(is_array($m) ? $m : [])) continue; // themes have their own page: Appearance → Themes
        $enabled = (int)$p['enabled'] === 1;
        $snapshot = is_array($p['manifest'] ?? null) ? $p['manifest'] : json_decode_array((string)($p['manifest'] ?? ''));
        $live = $enabled ? plugin_read_manifest($id) : ($snapshot !== [] ? $snapshot + ['id' => $id] : plugin_peek($id)); // a disabled plugin's code never runs: its manifest was read by the tokenizer at scan time
        $has_settings = $live !== null && (!empty($live['settings']) || !empty($live['admin_pages']));
        $update = $live !== null && version_compare((string)$live['version'], (string)$p['version'], '>') ? ' <span class="flag">' . t('%s on enable', $live['version']) . '</span>' : '';
        $menu = [];
        $extra = (string)hook('admin.plugin_ops', '', ['plugin' => $p]);
        if ($extra !== '') $menu[] = $extra;
        if ((int)$p['installed'] === 1 && !$enabled) $menu[] = action_form($list_url, '<button type="submit" class="danger">' . icon('trash') . t('Uninstall (drop data)') . '</button>', ['action' => 'uninstall', 'id' => $id], '', t('Delete everything %s saved in this forum? Its tables are dropped and the content in them (messages, entries, settings) cannot be brought back.', $id));
        if (!$enabled) $menu[] = action_form($list_url, '<button type="submit" class="danger">' . icon('x') . t('Remove files') . '</button>', ['action' => 'delete', 'id' => $id], '', t('Delete plugins/%s from disk? Its data stays in the database.', $id));
        $rows[] = [
            '<b>' . h($p['name']) . '</b>' . $update . ($live === null ? ' <span class="flag flag-danger">' . t('file missing') . '</span>' : '') . '<br><small class="muted plugin-desc">' . h((string)($m['description'] ?? '')) . '</small>',
            '<span class="mono small">' . h($id) . '</span><br><small class="muted">v' . h((string)$p['version']) . (!empty($m['author']) ? ' · ' . h((string)$m['author']) : '') . '</small>',
            $live === null ? '' : admin_switch($list_url, ['action' => $enabled ? 'disable' : 'enable', 'id' => $id], $enabled, $enabled ? t('Disable') : t('Enable')),
            '<div class="row-actions">' . ($has_settings && $enabled ? admin_drawer_link(admin_url('plugins', ['settings' => $id]), t('Settings')) : '') . admin_row_menu($menu) . '</div>',
        ];
    }
    // plugins add their tabs here (the Plugin Market adds Marketplace and Account) and draw the same row on their own pages
    $tabs = region_list('admin.plugins.tabs', ['installed' => ['label' => t('Installed'), 'url' => $list_url, 'active' => true, 'badge' => count($rows) ?: '', 'weight' => 0]], ['active' => 'installed']);
    $html = tabs($tabs) . '<div style="height:12px"></div>' . admin_table([t('Plugin'), t('ID / version'), t('Enabled'), ''], $rows, t('No plugins registered yet. Put a plugin in plugins/<id>/plugin.php and click "Scan plugins folder".'))
        . (themes() !== [] ? '<p class="muted small">' . t('Themes are listed under %s.', '<a href="' . h(admin_url('themes')) . '">' . t('Appearance → Themes') . '</a>') . '</p>' : '');
    $drawer = null;
    if (get_int('upload', 0) === 1) {
        $body = '<form method="post" action="' . h($list_url) . '" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="upload">'
            . '<p class="muted">' . t('A plugin package is a zip containing one folder named after the plugin id with plugin.php inside, the same layout as the plugins/ directory. Installing a newer version of an existing plugin keeps its settings.') . '</p>'
            . form_row(t('Plugin zip'), input('zip', '', ['type' => 'file', 'accept' => '.zip', 'required' => true]))
            . admin_form_actions(t('Install'), $list_url) . '</form>';
        $drawer = ['title' => t('Upload plugin'), 'sub' => t('Install from a zip file'), 'body' => $body, 'back' => $list_url];
    }
    $sid = get_str('settings', 40);
    if ($sid !== '' && ($m = plugin_manifest($sid)) !== null) {
        $form = plugin_settings_form($sid, admin_url('plugins', ['settings' => $sid]));
        $links = [];
        foreach ((array)($m['admin_pages'] ?? []) as $key => $def) {
            $label = is_array($def) ? t((string)($def['label'] ?? $key)) : (string)$key;
            if ($label !== '') $links[$label] = url('/admin/ext/' . $sid . '/' . $key);
        }
        $before = (string)hook('admin.plugin_settings.before', '', ['id' => $sid, 'manifest' => $m]); // e.g. the marketplace's licence block for a paid plugin
        $body = $form !== ''
            ? '<form method="post" action="' . h($list_url) . '">' . csrf_field() . '<input type="hidden" name="action" value="settings"><input type="hidden" name="id" value="' . h($sid) . '">' . $form . admin_form_actions(t('Save'), $list_url) . '</form>'
            : '<p class="muted">' . t('This plugin has no settings.') . ($links !== [] ? ' ' . t('Use the pages above.') : '') . '</p>';
        $drawer = ['title' => (string)$m['name'], 'sub' => 'v' . $m['version'] . (!empty($m['author']) ? ' · ' . $m['author'] : ''), 'body' => $before . $body, 'back' => $list_url, 'links' => $links];
    }
    $action = admin_drawer_link(admin_url('plugins', ['upload' => 1]), t('Upload plugin'), 'btn btn-primary', 'upload')
        . action_form($list_url, '<button class="btn" type="submit">' . icon('refresh') . t('Scan plugins folder') . '</button>', ['action' => 'sync'], 'inline')
        . (plugin_enabled('market') ? '' : ' <a class="btn" href="https://www.flatbb.com/market" target="_blank" rel="noopener">' . icon('external') . t('Marketplace') . '</a>'); // with the market plugin the Marketplace tab above is the way in
    // core addresses a plugin serves instead (router.routes): the admin should know who answers "/" or any other core page
    $taken = [];
    foreach (routes_taken_over() as $path => $handler) {
        $owner = '';
        foreach (array_keys(plugins()) as $pid) if (str_starts_with($handler, $pid . '_') && strlen($pid) > strlen($owner)) $owner = $pid;
        $taken[] = '<code>' . h($path) . '</code> → ' . h($owner !== '' ? (string)(plugins()[$owner]['name'] ?? $owner) : $handler);
    }
    if ($taken !== []) $html = '<div class="admin-note">' . icon('info') . '<div><b>' . t('Pages served by plugins') . '</b><br>' . t('These addresses of the forum are answered by a plugin instead of the core:') . ' ' . implode(', ', $taken) . '</div></div>' . $html;
    admin_page(t('Plugins'), $html, 'plugins', ['action' => '<div class="btn-row">' . $action . '</div>', 'drawer' => $drawer]);
}

/* ---------------------------------------------------------------- layout */

/**
 * Every item of a list region as the site shows it: the core's own entries plus what plugins add, in the effective order (hidden ones
 * included). Each plugin callback runs on its own with ctx ['layout' => true]; a plugin that adds nothing here (its card only shows on
 * some pages, or to members) is listed under its own id and name, so the admin can still place it. Plain HTML items take their label
 * from the card heading.
 */
function admin_layout_items(string $region): array
{
    $items = layout_core_items($region);
    foreach (hook_registry()['region.' . $region] ?? [] as $e) {
        $before = array_keys($items);
        try { $r = is_callable($e['fn']) ? ($e['fn'])($items, ['layout' => true]) : null; } catch (Throwable) { $r = null; }
        if (is_array($r)) $items = $r;
        $pid = (string)$e['plugin'];
        if ($pid !== '' && !isset($items[$pid]) && array_keys($items) === $before) $items[$pid] = ['label' => (string)(plugins()[$pid]['name'] ?? $pid)];
    }
    if (isset(menus_known()[$region])) $items = menu_apply($region, $items);
    $out = [];
    foreach ($items as $id => $it) {
        if (!is_array($it)) $it = ['html' => (string)$it];
        if (!isset($it['label'])) {
            $it['label'] = preg_match('~<h[1-6][^>]*>(.*?)</h[1-6]>~is', (string)($it['html'] ?? ''), $m)
                ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : (string)(plugins()[(string)$id]['name'] ?? $id);
        }
        $out[$id] = $it;
    }
    return layout_order_items($region, $out);
}

/** GET /admin/layout: the page is Widgets now; old links and bookmarks land there. */
function admin_page_layout(): never
{
    redirect(admin_url('widgets'), 301);
}

/**
 * GET|POST /admin/widgets (Admin → Appearance → Widgets): what shows in each area of the page. The areas by where they are (header,
 * left column, topic lists, right column, topic page, profile, footer): the plugins shown in each, switched off one by one, the
 * cards of a card stack in their order, the HTML blocks. Navigation lists live under Menus; every position, list and component
 * ones included, stays at hand under "All positions (advanced)".
 */
function admin_page_widgets(): never
{
    $list_url = admin_url('widgets');
    $blocks = json_decode_array(setting('layout_blocks', '[]'));
    if (is_post()) {
        check_csrf();
        $action = post_str('action', 20);
        $bid = post_str('id', 40);
        if ($action === 'item_on' || $action === 'item_off') {
            $map = json_decode_array(setting('layout_hidden_items', '{}'));
            $region = post_str('region', 60);
            $item = post_str('item', 200);
            if (!isset(regions_known()[$region]) || $item === '') fail(t('Choose a position.'), $list_url);
            if ($action === 'item_off') $map[$region][$item] = 1; else unset($map[$region][$item]);
            save_settings(['layout_hidden_items' => json_encode_value(array_filter($map))]);
            json_ok();
        }
        if ($action === 'item_up' || $action === 'item_down') {
            $region = post_str('region', 60);
            $item = post_str('item', 200);
            if (!isset(regions_known()[$region]) || $item === '') fail(t('Choose a position.'), $list_url);
            $ids = array_keys(admin_layout_items($region)); // the order as shown, saved order included
            $pos = array_search($item, $ids, true);
            $to = $pos === false ? -1 : ($action === 'item_up' ? $pos - 1 : $pos + 1);
            if ($pos === false || $to < 0 || $to >= count($ids)) json_ok();
            [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];
            $map = json_decode_array(setting('layout_item_order', '{}'));
            $map[$region] = array_values($ids);
            save_settings(['layout_item_order' => json_encode_value($map)]);
            json_ok();
        }
        if ($action === 'item_order') { // the chips were dragged into a new order
            $region = post_str('region', 60);
            if (!isset(regions_known()[$region])) fail(t('Choose a position.'), $list_url);
            $ids = array_values(array_filter(array_map('trim', explode(',', post_str('ids', 4000))), static fn(string $v): bool => $v !== ''));
            $map = json_decode_array(setting('layout_item_order', '{}'));
            $map[$region] = $ids;
            save_settings(['layout_item_order' => json_encode_value($map)]);
            json_ok();
        }
        if ($action === 'item_groups') { // which groups see each item of one list (the editor's buttons); only what is hidden is kept
            $region = post_str('region', 60);
            if (!isset(regions_known()[$region])) fail(t('Choose a position.'), $list_url);
            $not_for = [];
            foreach (groups() as $g) {
                $see = array_flip(array_map('strval', post_list('see_' . (int)$g['id'])));
                foreach (array_keys(admin_layout_items($region)) as $iid) if (!isset($see[(string)$iid])) $not_for[(string)$iid][] = (int)$g['id'];
            }
            $map = json_decode_array(setting('layout_item_groups', '{}'));
            $map[$region] = $not_for;
            save_settings(['layout_item_groups' => json_encode_value(array_filter($map))]);
            admin_log('layout.item_groups', $region);
            flash(t('Settings saved.'));
            redirect($list_url);
        }
        if ($action === 'plugin_on' || $action === 'plugin_off') {
            $map = json_decode_array(setting('layout_regions', '{}'));
            $hook = 'region.' . post_str('region', 60);
            $pid = post_str('plugin', 40);
            if ($action === 'plugin_off') $map[$hook][$pid] = 0; else unset($map[$hook][$pid]);
            save_settings(['layout_regions' => json_encode_value(array_filter($map))]);
            json_ok();
        }
        if ($action === 'block_delete') {
            $blocks = array_values(array_filter($blocks, static fn(array $b): bool => (string)($b['id'] ?? '') !== $bid));
            save_settings(['layout_blocks' => json_encode_value($blocks)]);
            admin_log('layout.block_delete', (string)post_int('id'));
            flash(t('Block deleted.'));
            redirect($list_url);
        }
        if ($action === 'block_on' || $action === 'block_off') {
            foreach ($blocks as &$b) if ((string)($b['id'] ?? '') === $bid) $b['enabled'] = $action === 'block_on' ? 1 : 0;
            unset($b);
            save_settings(['layout_blocks' => json_encode_value($blocks)]);
            json_ok();
        }
        $html = post_str('html', 65535);
        $region = post_str('region', 60);
        if ($html === '') fail(t('The HTML is empty.'), $list_url);
        if (!isset(regions_known()[$region])) fail(t('Choose a position.'), $list_url);
        $data = ['id' => $bid !== '' ? $bid : 'b' . substr(md5(uniqid('', true)), 0, 6), 'region' => $region, 'title' => post_str('title', 60), 'html' => $html, 'enabled' => post_int('enabled') ? 1 : 0, 'sort' => post_int('sort')];
        $found = false;
        foreach ($blocks as &$b) if ((string)($b['id'] ?? '') === $data['id']) { $b = $data; $found = true; }
        unset($b);
        if (!$found) $blocks[] = $data;
        save_settings(['layout_blocks' => json_encode_value(array_values($blocks))]);
        admin_log('layout.block_save', (string)post_int('id'));
        flash(t('Block saved.'));
        redirect($list_url);
    }
    /* the areas of the page, by where they are; each row: the plugins shown there, the cards of a stack, the blocks, Add block */
    $by_hook = [];
    foreach (hook_registry() as $hook => $entries) {
        if (!str_starts_with($hook, 'region.')) continue;
        foreach ($entries as $e) if ($e['plugin'] !== '') $by_hook[substr($hook, 7)][$e['plugin']] = true;
    }
    $count = [];
    foreach ($blocks as $b) $count[(string)$b['region']] = ($count[(string)$b['region']] ?? 0) + 1;
    $known = regions_known();
    $row = static function (string $name, string $title) use ($by_hook, $count, $list_url, $known): array {
        $desc = (string)($known[$name] ?? '');
        $chips = '';
        $list = str_contains($desc, '(list)');
        // in a list position every item has its own switch below, so a switch per plugin would only say the same twice. The one
        // exception: a plugin switched off for the whole position (the old Layout page could) hides all its items and none of their
        // switches, so it keeps its own switch here until it is on again
        foreach (array_keys($by_hook[$name] ?? []) as $pid) {
            $on = layout_plugin_enabled('region.' . $name, $pid);
            if ($list && $on) continue;
            $chips .= '<span class="chip' . ($list ? ' chip-off-note' : '') . '"' . ($list ? ' title="' . h(t('Everything this plugin adds here is switched off. Switch it on to show its items again.')) . '"' : '') . '>' . admin_switch($list_url, ['action' => $on ? 'plugin_off' : 'plugin_on', 'region' => $name, 'plugin' => $pid], $on, t('Show in this position')) . h(plugins()[$pid]['name'] ?? $pid) . ($list ? ' <small class="muted">' . t('switched off here') . '</small>' : '') . '</span>';
        }
        // single items of list regions (cards, links, tabs) can be hidden one by one and dragged into order; loop regions have no items outside a row
        if ($list) {
            $hidden = layout_hidden_items($name);
            $items = admin_layout_items($name);
            foreach ($items as $iid => $it) {
                $on = !isset($hidden[(string)$iid]);
                $chips .= '<span class="chip chip-item" draggable="true" data-item="' . h((string)$iid) . '" title="' . h(t('Drag to reorder')) . '"><span class="grip" aria-hidden="true">⋮⋮</span>' . admin_switch($list_url, ['action' => $on ? 'item_off' : 'item_on', 'region' => $name, 'item' => (string)$iid], $on, t('Show this item')) . h(cut((string)($it['label'] ?? $iid), 24)) . '</span>';
            }
        }
        return [
            '<b>' . h($title) . '</b><br><code class="small muted">' . h($name) . '</code>',
            $chips !== '' ? '<div class="chips"' . ($list ? ' data-sort-region="' . h($name) . '" data-sort-url="' . h($list_url) . '"' : '') . '>' . $chips . '</div>' : '<span class="muted small">—</span>',
            isset($count[$name]) ? (int)$count[$name] : '<span class="muted small">0</span>',
            '<div class="row-actions">' . ($name === 'composer.toolbar'
                ? admin_drawer_link(admin_url('widgets', ['groups' => $name]), t('Groups'), 'btn btn-sm', 'users') // buttons, not a place for HTML
                : admin_drawer_link(admin_url('widgets', ['block' => 'new', 'region' => $name]), t('Add block'), 'btn btn-sm', 'plus')) . '</div>',
        ];
    };
    $areas = [
        t('Every page') => ['main.before' => t('Above the content'), 'main.after' => t('Below the content'), 'head' => t('Inside <head> (meta tags, analytics)'), 'body.end' => t('Before </body> (scripts)')],
        t('Header') => ['header.left' => t('Next to the logo'), 'header.right.before_search' => t('Before the search box'), 'header.right.after_search' => t('After the search box')],
        t('Left column') => ['sidebar.left.top' => t('Above the menu'), 'sidebar.left.bottom' => t('At the bottom')],
        t('Topic lists') => ['topic_list.before' => t('Above the topics'), 'topic_list.after' => t('Below the topics')],
        t('Right column') => ['sidebar.right.top' => t('Above the cards'), 'sidebar.right.cards' => t('Cards'), 'sidebar.right.bottom' => t('Below the cards')],
        t('Topic page') => ['topic.header' => t('Under the title'), 'topic.replies_after' => t('Before the reply box'), 'topic.sidebar.top' => t('Sidebar, above the cards'), 'topic.sidebar.cards' => t('Sidebar cards'), 'topic.sidebar.bottom' => t('Sidebar, below the cards')],
        t('Profile') => ['user.profile.after' => t('Inside the profile card'), 'member.sections' => t('Sections beside the lists'), 'user.profile.cards' => t('Cards beside the lists')],
        t('Editor') => ['composer.toolbar' => t('Toolbar buttons')],
        t('Footer') => ['footer.left' => t('Left'), 'footer.right' => t('Right')],
    ];
    $html = '<p class="muted small">' . t('What shows in each area of the page: the cards of a sidebar in their order, what each plugin puts there (switch one off to hide it in that place only), and HTML blocks of your own.')
        . ' <a href="' . h(admin_url('menus')) . '">' . t('The links of the site are under Menus.') . '</a></p>';
    foreach ($areas as $area => $positions) {
        $rows = [];
        foreach ($positions as $name => $title) if (isset($known[$name])) $rows[] = $row($name, $title);
        if ($rows !== []) $html .= '<h3 class="admin-sub">' . h($area) . '</h3>' . admin_table([t('Position'), t('Shown here'), t('Blocks'), ''], $rows);
    }
    /* HTML blocks */
    $rows = [];
    foreach ($blocks as $b) {
        $rows[] = [
            '<b>' . h((string)($b['title'] ?: t('Untitled'))) . '</b><br><small class="muted">' . h(cut(strip_tags((string)$b['html']), 60)) . '</small>',
            '<code>' . h((string)$b['region']) . '</code>', (int)($b['sort'] ?? 0),
            admin_switch($list_url, ['action' => !empty($b['enabled']) ? 'block_off' : 'block_on', 'id' => $b['id']], !empty($b['enabled']), t('Enabled')),
            '<div class="row-actions">' . admin_drawer_link(admin_url('widgets', ['block' => $b['id']]), t('Edit')) . admin_row_menu([admin_drawer_link(admin_url('widgets', ['delete' => $b['id']]), t('Delete'), 'danger', 'trash')]) . '</div>',
        ];
    }
    $html .= '<h3 class="admin-sub">' . t('HTML blocks') . '</h3><p class="muted small">' . t('Ads, notices or widgets placed in any position without writing a plugin.') . '</p>'
        . admin_table([t('Block'), t('Position'), t('Sort'), t('Enabled'), ''], $rows, t('No HTML blocks yet.'));
    /* every position, for plugin authors and for finding where something comes from */
    $rows = [];
    foreach ($known as $name => $desc) {
        $r = $row($name, $name);
        $r[0] = '<code>' . h($name) . '</code><br><small class="muted">' . h($desc) . '</small>';
        $rows[] = $r;
    }
    $html .= '<details class="admin-advanced"><summary>' . t('All positions (advanced)') . '</summary><p class="muted small">' . t('Every position a plugin or an HTML block can occupy, the menus and the small ones inside topic rows and posts included. In a list position, drag the items into the order you want.') . '</p>'
        . admin_table([t('Position'), t('Plugins'), t('Blocks'), ''], $rows) . '</details>';
    /* drawers */
    $drawer = null;
    $bid = get_str('block', 40);
    $del = get_str('delete', 40);
    $find = static function (string $id) use ($blocks): ?array { foreach ($blocks as $b) if ((string)($b['id'] ?? '') === $id) return $b; return null; };
    if (get_str('groups', 60) === 'composer.toolbar') {
        $gs = groups();
        $not_for = layout_group_items('composer.toolbar');
        $rows = [];
        foreach (admin_layout_items('composer.toolbar') as $iid => $it) {
            if (preg_match('/^sep\d+$/', (string)$iid)) continue;
            $r = [h((string)$it['label'])];
            foreach ($gs as $g) $r[] = '<input type="checkbox" name="see_' . (int)$g['id'] . '[]" value="' . h((string)$iid) . '" aria-label="' . h((string)$g['name'] . ': ' . $it['label']) . '"' . (in_array((int)$g['id'], array_map('intval', (array)($not_for[(string)$iid] ?? [])), true) ? '' : ' checked') . '>';
            $rows[] = $r;
        }
        $seps = '';
        foreach ($gs as $g) foreach (['sep1', 'sep2'] as $s) $seps .= '<input type="hidden" name="see_' . (int)$g['id'] . '[]" value="' . $s . '">';
        $body = '<form method="post" action="' . h($list_url) . '">' . csrf_field() . '<input type="hidden" name="action" value="item_groups"><input type="hidden" name="region" value="composer.toolbar">' . $seps
            . '<p class="muted small">' . t('Untick a button to hide it from a group. This only hides the button: what a group may do, such as uploading files, is set under Groups.') . '</p>'
            . admin_table(array_merge([t('Button')], array_map(static fn(array $g): string => h((string)$g['name']), array_values($gs))), $rows)
            . admin_form_actions(t('Save'), $list_url) . '</form>';
        $drawer = ['title' => t('Toolbar buttons'), 'sub' => t('Who sees each button'), 'body' => $body, 'back' => $list_url];
    } elseif ($bid !== '') {
        $edit = $find($bid) ?? ['id' => '', 'region' => get_str('region', 60), 'title' => '', 'html' => '', 'enabled' => 1, 'sort' => 0];
        $positions = [];
        foreach (regions_known() as $name => $desc) $positions[$name] = $name;
        $body = '<form method="post" action="' . h($list_url) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . h((string)$edit['id']) . '">'
            . form_row(t('Title (admin only)'), input('title', (string)$edit['title']))
            . '<div class="form-grid">' . form_row(t('Position'), select('region', $positions, (string)$edit['region'])) . form_row(t('Sort'), input('sort', (string)(int)$edit['sort'], ['type' => 'number'])) . '</div>'
            . form_row(t('HTML'), textarea('html', (string)$edit['html'], ['rows' => 10, 'class' => 'mono']))
            . '<div class="form-row">' . checkbox('enabled', !empty($edit['enabled']), t('Enabled')) . '</div>'
            . admin_form_actions(t('Save'), $list_url) . '</form>';
        $drawer = ['title' => $edit['id'] !== '' ? (string)($edit['title'] ?: t('Untitled')) : t('New HTML block'), 'sub' => $edit['id'] !== '' ? t('Edit block') : '', 'body' => $body, 'back' => $list_url];
    } elseif ($del !== '' && ($b = $find($del)) !== null) {
        $body = '<form method="post" action="' . h($list_url) . '">' . csrf_field() . '<input type="hidden" name="action" value="block_delete"><input type="hidden" name="id" value="' . h((string)$b['id']) . '">'
            . '<p>' . t('Delete the block "%s"?', (string)($b['title'] ?: t('Untitled'))) . '</p>'
            . '<div class="form-actions sticky"><button type="submit" class="btn btn-danger">' . icon('trash') . t('Delete block') . '</button><a class="btn btn-ghost" href="' . h($list_url) . '" data-drawer-close>' . t('Cancel') . '</a></div></form>';
        $drawer = ['title' => t('Delete block'), 'sub' => (string)($b['title'] ?? ''), 'body' => $body, 'back' => $list_url];
    }
    admin_page(t('Widgets'), $html, 'widgets', ['action' => admin_drawer_link(admin_url('widgets', ['block' => 'new']), t('Add HTML block'), 'btn btn-primary', 'plus'), 'drawer' => $drawer]);
}

/* ---------------------------------------------------------------- cron */

function admin_page_cron(): never
{
    if (is_post()) {
        check_csrf();
        $r = cron_run(true);
        flash(t('Ran %d jobs.', count($r)));
        redirect(admin_url('cron'));
    }
    $state = [];
    foreach (all('SELECT * FROM fb_cron') as $r) $state[$r['name']] = $r;
    $html = '<div class="admin-toolbar">' . action_form(admin_url('cron'), '<button class="btn btn-primary">' . icon('refresh') . t('Run all jobs now') . '</button>') . '</div>';
    $html .= '<div class="table-wrap"><table class="admin"><thead><tr><th>' . t('Job') . '</th><th>' . t('Interval') . '</th><th>' . t('Last run') . '</th><th>' . t('Status') . '</th><th>' . t('Runs') . '</th></tr></thead><tbody>';
    foreach (cron_jobs() as $name => $job) {
        $s = $state[$name] ?? null;
        $html .= '<tr><td><code>' . h($name) . '</code></td><td>' . (int)(cron_interval($job) / 60) . ' min</td><td>' . ($s ? human_time((int)$s['last_run']) : '-') . '</td><td>' . h((string)($s['last_status'] ?? '')) . '</td><td>' . (int)($s['run_count'] ?? 0) . '</td></tr>';
    }
    $html .= '</tbody></table></div>';
    $html .= '<div class="admin-form" style="margin-top:16px"><h3>' . t('How to trigger') . '</h3><p>' . t('Call one of these every minute from your server or an external cron service:') . '</p><pre>GET ' . h(absolute_url('/cron', ['key' => setting('cron_key')])) . "\n" . 'php ' . h(ROOT) . '/flatbb cron</pre></div>';
    admin_page(t('Scheduled jobs'), $html, 'cron');
}

/* ---------------------------------------------------------------- tools */

function admin_page_tools(): never
{
    if (is_post()) {
        check_csrf();
        switch (post_str('action', 30)) {
            case 'search_rebuild': flash(t('%d posts re-indexed.', search_rebuild())); break;
            case 'rerender': flash(t('%d posts rendered again.', posts_rerender())); admin_log('tools.rerender'); break;
            case 'recount':
                foreach (categories() as $c) category_refresh_stats((int)$c['id']);
                q('UPDATE fb_users SET topic_count=(SELECT COUNT(*) FROM fb_topics WHERE fb_topics.user_id=fb_users.id AND is_deleted=0), post_count=(SELECT COUNT(*) FROM fb_posts WHERE fb_posts.user_id=fb_users.id AND is_deleted=0 AND floor>0)');
                tags_refresh_counts(); // visible topics only, as everywhere else
                save_settings(['stats_cache' => '']);
                flash(t('Counters recalculated.'));
                break;
            case 'clear_cache':
                foreach (glob(CACHE_DIR . '/*') ?: [] as $f) if (is_file($f) && !str_starts_with(basename($f), 'plugins.')) @unlink($f);
                save_settings(['stats_cache' => '', 'assets_ver' => (string)now()]); // a new address for app.css / app.js, so browsers and proxies fetch them again
                clearstatcache(true);
                plugin_assets_build();
                flash(t('Cache cleared.'));
                break;
            case 'schema': schema_install(); admin_log('tools.schema'); flash(t('Schema upgraded.')); break;
            case 'import_sqlite':
                $file = post_str('sqlite_file', 300);
                try {
                    set_time_limit(0);
                    $r = migrate_import_sqlite($file);
                    admin_log('tools.import', $file);
                    flash(t('Imported %d tables in %ss. Copy uploads/ and plugins/ manually if you have not yet.', count($r['tables']), (string)$r['seconds']));
                } catch (Throwable $e) {
                    fail(t('Import failed: %s', $e->getMessage()), admin_url('tools'));
                }
                break;
            default: fire('admin.tool', ['action' => post_str('action', 30)]);
        }
        redirect(admin_url('tools'));
    }
    $tools = [
        ['search_rebuild', t('Rebuild search index'), t('Re-index every post. Run after importing data or switching database.')],
        ['rerender', t('Render posts again'), t('Rebuild the stored HTML of every post from its Markdown. Run after a FlatBB update that changed how Markdown is rendered.')],
        ['recount', t('Recalculate counters'), t('Fix topic/reply counts on users, categories and tags.')],
        ['clear_cache', t('Clear cache'), t('Removes data/cache files, rebuilds plugin assets and gives app.css and app.js a new address, so browsers fetch them again.')],
        ['schema', t('Upgrade database schema'), t('Create any missing tables, columns and indexes (safe to repeat).')],
    ];
    $tools = (array)hook('admin.tools', $tools, []);
    $html = '<div class="table-wrap"><table class="admin"><tbody>';
    foreach ($tools as [$action, $label, $desc]) {
        $html .= '<tr><td><b>' . h($label) . '</b><br><small class="muted">' . h($desc) . '</small></td><td style="text-align:right">' . action_form(admin_url('tools'), '<button class="btn btn-sm">' . t('Run') . '</button>', ['action' => $action]) . '</td></tr>';
    }
    $html .= '</tbody></table></div>';
    $html .= admin_tools_security_html();
    $html .= '<form method="post" action="' . h(admin_url('tools')) . '" class="admin-form" style="margin-top:16px" data-confirm="' . t('This empties the current database tables and replaces them with the SQLite data. Continue?') . '">' . csrf_field() . '<input type="hidden" name="action" value="import_sqlite"><h3>' . t('Import from SQLite') . '</h3><p class="muted">' . t('Moving from SQLite to MySQL: install this copy on MySQL, enable the same plugins, then import the old data/flatbb.sqlite file. Ids are preserved; the search index and counters are rebuilt. Copy uploads/ yourself.') . '</p>'
        . form_row(t('Path to the SQLite file on this server'), input('sqlite_file', '', ['placeholder' => DATA_DIR . '/old-flatbb.sqlite'])) . '<button type="submit" class="btn btn-danger">' . t('Import') . '</button></form>';
    admin_page(t('Tools'), $html, 'tools');
}

/** Tools page: the last admin actions and the last CSP reports (the security plugin shows the full history). */
function admin_tools_security_html(): string
{
    $rows = [];
    foreach (admin_log_recent(15) as $l) {
        $rows[] = [human_time((int)$l['created_at']), user_link($l['user'] ?? null, 'user-link plain'), '<code>' . h((string)$l['action']) . '</code> ' . h((string)$l['target']) . ((string)$l['detail'] !== '' ? '<br><small class="muted">' . h(cut((string)$l['detail'], 120)) . '</small>' : ''), '<small class="muted">' . h((string)$l['ip']) . '</small>'];
    }
    $html = '<div class="admin-form" style="margin-top:16px"><h3>' . t('Recent admin actions') . '</h3><p class="muted small">' . t('Who changed what, with the real address of the browser that did it. Kept for 180 days.') . '</p>'
        . admin_table([t('When'), t('Who'), t('Action'), 'IP'], $rows, t('Nothing logged yet.')) . '</div>';
    $mode = setting('csp_mode', 'report');
    $reports = csp_reports(10);
    $rrows = [];
    foreach ($reports as $r) $rrows[] = [h((string)($r['at'] ?? '')), '<code>' . h((string)($r['directive'] ?? '')) . '</code>', h((string)($r['blocked'] ?? '')), '<small class="muted">' . h((string)($r['page'] ?? '')) . '</small>'];
    $html .= '<div class="admin-form" style="margin-top:16px"><h3>' . t('Content Security Policy') . '</h3><p class="muted small">'
        . h(match ($mode) { 'enforce' => t('Enforced: the browser blocks scripts that are not part of the forum or a plugin.'), 'off' => t('Off. Turn it on under Settings → Security.'), default => t('Report only: violations are logged here but nothing is blocked. Switch to Enforce under Settings → Security once the list stays empty for a while.') })
        . '</p>' . ($mode === 'off' ? '' : admin_table([t('When'), t('Directive'), t('Blocked'), t('Page')], $rrows, t('No reports.'))) . '</div>';
    return $html;
}

/* ---------------------------------------------------------------- updates */

/** GET|POST /admin/updates: the installed version, the latest release (checked daily by cron) and the one-click upgrade. */
function admin_page_updates(): never
{
    if (is_post()) {
        check_csrf();
        switch (post_str('action', 30)) {
            case 'update_check':
                $i = upgrade_check(true);
                flash(!empty($i['error']) ? t('Update check failed: %s', (string)$i['error']) : t('Latest release: %s (installed %s).', (string)$i['version'], FLATBB_VERSION), !empty($i['error']) ? 'error' : 'info');
                break;
            case 'upgrade':
                try {
                    $v = upgrade_apply(null);
                    admin_log('tools.upgrade', $v);
                    flash(t('Upgraded to FlatBB %s. A backup of the previous files is in data/.', $v));
                } catch (Throwable $e) {
                    fail(t('Upgrade failed: %s', $e->getMessage()), admin_url('updates'));
                }
                break;
            default: fail(t('Unknown action.'), admin_url('updates'));
        }
        redirect(admin_url('updates'));
    }
    $latest = json_decode_array(setting('core_update_cache', ''));
    $newer = upgrade_available();
    $html = '<div class="admin-form"><h3>' . ($newer ? t('FlatBB %s is available', (string)$latest['version']) : t('FlatBB is up to date')) . '</h3>'
        . '<p>' . t('Installed: flatbb %s.', FLATBB_VERSION) . ' ' . (!empty($latest['version']) ? t('Latest: %s (checked %s).', (string)$latest['version'], human_time((int)($latest['checked_at'] ?? 0))) : t('Not checked yet.')) . '</p>'
        . '<p class="muted small">' . t('The marketplace is asked once a day by the scheduled jobs; a "new" mark appears in the menu when a newer release exists. Upgrading replaces the core files and keeps your data, uploads, settings and plugins; a backup of the previous files is written to data/.') . '</p><div class="btn-row">'
        . ($newer ? action_form(admin_url('updates'), '<button class="btn btn-primary">' . icon('download') . t('Upgrade to %s', (string)$latest['version']) . '</button>', ['action' => 'upgrade'], '', t('Upgrade now? Back up your database first. Core files are replaced; data, uploads and your plugins are kept.')) : '')
        . action_form(admin_url('updates'), '<button class="btn">' . icon('refresh') . t('Check for updates') . '</button>', ['action' => 'update_check'])
        . (!empty($latest['url']) ? '<a class="btn btn-ghost" href="' . h((string)$latest['url']) . '" target="_blank" rel="noopener">' . t('Release notes') . '</a>' : '') . '</div></div>';
    admin_page(t('Updates'), $html, 'updates');
}
