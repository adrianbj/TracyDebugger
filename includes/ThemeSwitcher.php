<?php namespace ProcessWire;

/**
 * Theme Switcher: session-only overrides of the admin theme module and of the active admin
 * theme's own choice settings (radios, select, checkboxes), as its module config form offers them.
 *
 * Nothing is written to the database. Overrides are applied before ProcessWire::ready, because
 * ProcessWire inits the admin theme (a conditional autoload module) at the start of
 * ProcessWire::ready, before any module's ready() runs. The settings a theme offers can only be
 * read from its config form once it has loaded, so the panel stores them in the session
 * (optionsKey) when it renders, and a submitted choice is checked against that.
 */
class TracyThemeSwitcher {

    const sessionKey = 'tracyThemeSwitcher';
    const optionsKey = 'tracyThemeSwitcherOptions';

    /**
     * Checkbox settings with more options than this are left out
     */
    const maxMultipleOptions = 12;

    /**
     * Settings left out of the panel: module => [setting names]
     *
     * AdminThemeBridge colorScheme: Bridge's top navigation has a light/dark/auto toggle, kept in the
     * browser, that wins over this setting, so an override of it doesn't show for anyone who has used
     * the toggle. Developers switch light/dark with the toggle instead.
     */
    public static $skipSettings = array(
        'AdminThemeBridge' => array('colorScheme'),
    );

    /**
     * [user, saved admin_theme value] to put back after the admin theme has initialised
     */
    protected static $savedUserTheme = null;

    protected static $savedModule = null;

    /**
     * module => its saved config data, kept by apply() before it overrides it
     */
    protected static $savedConfig = array();

    public static function register() {
        wire()->addHookBefore('ProcessWire::ready', function(HookEvent $event) {
            TracyThemeSwitcher::processPost();
            TracyThemeSwitcher::apply();
        });
        /* added here, not from apply(): a hook added while ProcessWire::ready's hooks run isn't run for that call */
        wire()->addHookAfter('ProcessWire::ready', function(HookEvent $event) {
            TracyThemeSwitcher::restoreUserTheme();
        });
    }

    /**
     * Whether theme settings can be overridden: that needs ModulesConfigs (the in-memory module config
     * and the config form builder), which ProcessWire has since 3.0.218. Before that, only the admin
     * theme itself can be switched.
     */
    public static function settingsSupported() {
        return version_compare(wire('config')->version, '3.0.218', '>=');
    }

    /**
     * Installed admin theme modules: name => title
     *
     * Like the admin_theme field (FieldtypeModule), a module is an admin theme when AdminTheme is one
     * of its parent classes: a name starting with AdminTheme isn't enough (eg. AdminThemeBoss is an
     * add-on that styles AdminThemeUikit). Checking the parents loads the class, not the module.
     */
    public static function adminThemes() {
        static $themes = null;
        if($themes !== null) return $themes;
        $themes = array();
        $modules = wire('modules');
        foreach($modules->findByPrefix('AdminTheme') as $name) {
            $ns = $modules->getModuleNamespace($name);
            if(!in_array('AdminTheme', wireClassParents($ns ? "$ns$name" : $name))) continue;
            $info = $modules->getModuleInfo($name);
            $themes[$name] = !empty($info['title']) ? $info['title'] : $name;
        }
        return $themes;
    }

    /**
     * Session overrides: ['module' => name, 'settings' => [module => [setting => value]]]
     */
    public static function overrides() {
        $o = wire('session')->get(self::sessionKey);
        if(!is_array($o)) $o = array();
        if(!isset($o['settings']) || !is_array($o['settings'])) $o['settings'] = array();
        return $o;
    }

    public static function hasOverrides() {
        $o = self::overrides();
        return isset($o['module']) || count($o['settings']) > 0;
    }

    /**
     * The saved admin theme of the user (or the default), before any override
     */
    public static function savedModule() {
        if(self::$savedModule !== null) return self::$savedModule;
        $value = self::$savedUserTheme !== null ? self::$savedUserTheme[1] : wire('user')->admin_theme;
        if(is_object($value)) $value = wireClassName($value, false);
        elseif(ctype_digit((string) $value) && (int) $value) $value = wire('modules')->getModuleClass((int) $value);
        $value = (string) $value;
        if(!$value) $value = (string) wire('config')->defaultAdminTheme;
        return self::$savedModule = $value;
    }

    /**
     * The saved config data of a module: what apply() kept before overriding it, else the module's config
     */
    public static function savedConfig($module) {
        if(isset(self::$savedConfig[$module])) return self::$savedConfig[$module];
        $data = wire('modules')->getConfig($module);
        return is_array($data) ? $data : array();
    }

    /**
     * A setting value as the string the panel compares and posts: checkbox values (arrays) as a
     * sorted, comma-separated list
     */
    public static function valueString($value) {
        if(is_bool($value)) return $value ? '1' : '0';
        if(is_array($value)) {
            $value = array_map('strval', array_filter($value, 'is_scalar'));
            sort($value);
            return implode(',', array_unique($value));
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Settings of a theme the panel last offered: [setting => ['values' => [...], 'saved' => value, 'multiple' => bool]]
     */
    public static function offered($module) {
        $offered = wire('session')->get(self::optionsKey);
        return is_array($offered) && isset($offered[$module]) && is_array($offered[$module]) ? $offered[$module] : array();
    }

    public static function setOffered($module, array $settings) {
        $offered = wire('session')->get(self::optionsKey);
        if(!is_array($offered)) $offered = array();
        $offered[$module] = $settings;
        wire('session')->set(self::optionsKey, $offered);
    }

    /**
     * Store a panel form submission in the session
     */
    public static function processPost() {
        $input = wire('input');
        $session = wire('session');
        if(!$input->post('tracyThemeSwitcher')) return;
        if(!$session->CSRF->hasValidToken()) return;

        $session->removeFor('AdminThemeUikit', 'prnav');
        $session->removeFor('AdminThemeUikit', 'sidenav');

        if($input->post('tracyResetThemeSwitcher')) {
            $session->remove(self::sessionKey);
            return;
        }

        $o = self::overrides();

        $module = (string) $input->post('tracyThemeSwitcherModule');
        if($module !== '' && isset(self::adminThemes()[$module])) {
            if($module === self::savedModule()) unset($o['module']); else $o['module'] = $module;
        }

        /* one level of array only: WireInput drops deeper levels ($config->wireInputArrayDepth = 1),
           so a checkbox setting is posted as one comma-separated value */
        $posted = $input->post('tracyThemeSwitcherSetting');
        $mod = (string) $input->post('tracyThemeSwitcherTheme');
        if(is_array($posted) && isset(self::adminThemes()[$mod]) && self::settingsSupported()) {
            $offered = self::offered($mod);
            foreach($posted as $key => $value) {
                if(!isset($offered[$key]) || !is_scalar($value)) continue;
                $value = (string) $value;
                if(!empty($offered[$key]['multiple'])) {
                    $items = $value === '' ? array() : explode(',', $value);
                    if(array_diff($items, $offered[$key]['values'])) continue;
                    $value = self::valueString($items);
                    $override = $value === '' ? array() : explode(',', $value);
                } else {
                    if(!in_array($value, $offered[$key]['values'], true)) continue;
                    $override = $value;
                }
                if($value === $offered[$key]['saved']) unset($o['settings'][$mod][$key]);
                else $o['settings'][$mod][$key] = $override;
            }
            if(empty($o['settings'][$mod])) unset($o['settings'][$mod]);
        }

        if(!isset($o['module']) && empty($o['settings'])) $session->remove(self::sessionKey);
        else $session->set(self::sessionKey, $o);
    }

    /**
     * Apply the session overrides to this request, in memory only
     */
    public static function apply() {
        if(!self::hasOverrides()) return;
        $page = wire('page');
        if(!$page || !$page->id || $page->template != 'admin') return;

        $o = self::overrides();
        $modules = wire('modules');
        $input = wire('input');

        if(isset($o['module']) && isset(self::adminThemes()[$o['module']])) {
            /* the admin theme modules read $user->admin_theme when they init, at the start of
               ProcessWire::ready; put the saved value back once they have, so nothing after that
               (eg. the admin_theme field on the Profile and user edit screens) sees the override,
               and a save of those forms can't store it */
            $user = wire('user');
            self::$savedUserTheme = array($user, $user->get('admin_theme'));
            $user->setQuietly('admin_theme', $o['module']);
        }

        if(!self::settingsSupported()) return;

        $saved = array();
        foreach($o['settings'] as $mod => $values) {
            if(!isset(self::adminThemes()[$mod])) continue;
            /* the module's own settings screen shows and saves its saved settings */
            if($page->process == 'ProcessModule' && $input->get('name') === $mod) continue;
            if(isset(self::$skipSettings[$mod])) $values = array_diff_key($values, array_flip(self::$skipSettings[$mod]));
            if(empty($values)) continue;
            $id = $modules->getModuleID($mod);
            $data = $modules->getConfig($mod);
            if(!is_array($data)) $data = array();
            $saved[$mod] = array($id, $data);
            self::$savedConfig[$mod] = $data;
            $modules->configs->configData($id, array_merge($data, $values));
        }

        if(count($saved)) {
            /* Modules::saveConfig($class, $property, $value) merges the in-memory config, which would
               save the overrides with it: put the saved config back before any save of these modules */
            wire()->addHookBefore('Modules::saveConfig', function(HookEvent $event) use ($saved) {
                $class = $event->arguments(0);
                $name = is_object($class) ? wireClassName($class, false) : wireClassName((string) $class, false);
                if(!isset($saved[$name])) return;
                list($id, $data) = $saved[$name];
                $event->wire('modules')->configs->configData($id, $data);
            });
        }
    }

    public static function restoreUserTheme() {
        if(self::$savedUserTheme === null) return;
        list($user, $value) = self::$savedUserTheme;
        $user->setQuietly('admin_theme', $value);
    }

    /**
     * The choice settings of an admin theme's config form, in form order:
     * [name => ['label' => ..., 'options' => [value => label], 'value' => current value (valueString),
     *           'multiple' => bool, 'visible' => bool]]
     *
     * Single choice: radios and select. Multiple choice: checkboxes with up to maxMultipleOptions
     * options (not listboxes or asmSelects, which list things like every Inputfield type).
     * Settings named with a leading underscore are actions, not settings (eg. "set this theme for a
     * role"), so they are left out. A setting is visible when its showIf (and its parents') holds
     * for the current values, as far as those conditions can be read. The form is built with
     * ModulesConfigs directly, not the hookable Modules::getModuleConfigInputfields(), so modules
     * that add to config forms (and may act on input there) aren't involved.
     */
    public static function themeSettings($module) {
        if(!self::settingsSupported()) return array();
        $form = wire('modules')->configs->getModuleConfigInputfields($module);
        if(!$form) return array();

        $settings = array();
        $showIfs = array();
        foreach($form->getAll() as $f) {
            if(!$f instanceof InputfieldSelect) continue;
            $multiple = $f instanceof InputfieldSelectMultiple;
            if($multiple && !$f instanceof InputfieldCheckboxes) continue;
            $name = (string) $f->attr('name');
            if($name === '' || strpos($name, '_') === 0) continue;
            if(isset(self::$skipSettings[$module]) && in_array($name, self::$skipSettings[$module], true)) continue;
            $options = $f->getOptions();
            if(count($options) < ($multiple ? 1 : 2)) continue;
            if($multiple && count($options) > self::maxMultipleOptions) continue;
            if($multiple && strpos(implode('', array_keys($options)), ',') !== false) continue;
            $settings[$name] = array(
                'label' => self::plainLabel($f->label, $name),
                'options' => self::optionLabels($options),
                'value' => self::valueString($f->val()),
                'multiple' => $multiple,
            );
            $conditions = array();
            for($p = $f; $p; $p = $p->getParent()) {
                if($p->showIf) $conditions[] = (string) $p->showIf;
            }
            $showIfs[$name] = $conditions;
        }

        $values = array();
        foreach($settings as $name => $s) $values[$name] = $s['value'];
        foreach($settings as $name => $s) {
            $visible = true;
            foreach($showIfs[$name] as $showIf) {
                if(self::showIfHolds($showIf, $values) === false) $visible = false;
            }
            $settings[$name]['visible'] = $visible;
        }
        return $settings;
    }

    /**
     * Whether a showIf like "name=value" or "a=1, b!=''" holds for the given values: null when it
     * can't be read (a field that isn't one of the given ones, or another operator)
     */
    protected static function showIfHolds($showIf, array $values) {
        foreach(explode(',', $showIf) as $part) {
            if(!preg_match('/^\s*([A-Za-z_][\w]*)\s*(!=|=)\s*(.*?)\s*$/', $part, $m)) return null;
            if(!array_key_exists($m[1], $values)) return null;
            $expected = trim($m[3], "'\"");
            $is = (string) $values[$m[1]] === $expected;
            if($m[2] === '!=') $is = !$is;
            if(!$is) return false;
        }
        return true;
    }

    /**
     * Option labels as short plain text: value => ['short' => ..., 'full' => ...]
     *
     * The short label leaves out bracketed notes, eg. "(RECOMMENDED)", "(default)", or a bracketed
     * link like "([example](url))", unless that would make two options read the same.
     */
    protected static function optionLabels(array $options) {
        $labels = array();
        foreach($options as $value => $label) {
            $full = self::plainLabel($label, $value);
            $short = preg_replace('/\s*\((?:[^()]|\([^()]*\))*\)/', '', $full);
            $short = trim(preg_replace('/\s+/', ' ', $short));
            $labels[(string) $value] = array('short' => $short !== '' ? $short : $full, 'full' => $full);
        }
        $counts = array_count_values(array_map(function($l) { return $l['short']; }, $labels));
        foreach($labels as $value => $l) {
            if($counts[$l['short']] > 1) $labels[$value]['short'] = $l['full'];
        }
        return $labels;
    }

    /**
     * An inputfield or option label as plain text: without markup, [span.x] tags or markdown links
     */
    protected static function plainLabel($label, $fallback) {
        $label = (string) $label;
        $label = preg_replace('/\[\/?span[^\]]*\]/', '', $label);
        $label = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $label);
        $label = preg_replace('/\(\s*\)/', '', $label);
        $label = trim(preg_replace('/\s+/', ' ', strip_tags($label)));
        return $label !== '' ? $label : (string) $fallback;
    }

}
