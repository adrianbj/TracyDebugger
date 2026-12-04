<?php namespace ProcessWire;

use Tracy\Debugger;

class ThemeSwitcherPanel extends BasePanel {

    private $name = 'themeSwitcher';
    private $label = 'Theme Switcher';

    public function getTab() {
        if(TracyDebugger::isAdditionalBar()) return;
        Debugger::timer($this->name);

        require_once __DIR__ . '/../includes/ThemeSwitcher.php';
        $color = TracyThemeSwitcher::hasOverrides() ? TracyDebugger::COLOR_WARN : TracyDebugger::COLOR_NORMAL;

        $this->icon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="3 3 18 18"><path fill="' . $color . '" fill-rule="evenodd" d="M12 21a9 9 0 0 1 0-18c4.97 0 9 3.582 9 8c0 1.06-.474 2.078-1.318 2.828c-.844.75-1.989 1.172-3.182 1.172H14a2 2 0 0 0-1 3.75A1.3 1.3 0 0 1 12 21ZM7 10.5a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0ZM11 7.5a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0ZM15 10.5a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0Z"/></svg>';

        return $this->buildTab($this->label);
    }

    public function getPanel() {
        $out = $this->buildPanelHeader($this->label);
        $out .= $this->openPanel();

        $overrides = TracyThemeSwitcher::overrides();
        $themes = TracyThemeSwitcher::adminThemes();
        $savedModule = TracyThemeSwitcher::savedModule();
        $adminTheme = $this->wire('adminTheme');
        $current = $adminTheme ? wireClassName($adminTheme, false) : $savedModule;

        $out .= '<form name="themeSwitcherPanel" action="' . htmlspecialchars(TracyDebugger::inputUrl(true), ENT_QUOTES, 'UTF-8') . '" method="post">'
            . $this->csrfInput()
            . '<input type="hidden" name="tracyThemeSwitcher" value="1" />';

        $themeOptions = array();
        foreach($themes as $name => $title) $themeOptions[$name] = array('short' => $title, 'full' => $title);

        $out .= '<table style="width:100% !important"><tbody>';
        $out .= $this->selectRow('Admin theme', 'tracyThemeSwitcherModule', $themeOptions, $savedModule, $current, isset($overrides['module']));

        if(isset($themes[$current]) && TracyThemeSwitcher::settingsSupported()) {
            $settings = TracyThemeSwitcher::themeSettings($current);
            $savedConfig = TracyThemeSwitcher::savedConfig($current);
            $previous = TracyThemeSwitcher::offered($current);
            $themeOverrides = isset($overrides['settings'][$current]) ? $overrides['settings'][$current] : array();
            $offered = array();
            foreach($settings as $key => $s) {
                $isOverridden = array_key_exists($key, $themeOverrides);
                /* the saved value is the module's saved config, so a save on its settings screen shows here
                   straight away; a setting that has never been saved has its default, which is the form
                   value unless it's overridden, when it's the value recorded before */
                if(array_key_exists($key, $savedConfig)) $saved = TracyThemeSwitcher::valueString($savedConfig[$key]);
                elseif($isOverridden && isset($previous[$key])) $saved = $previous[$key]['saved'];
                else $saved = $s['value'];
                $offered[$key] = array('values' => array_map('strval', array_keys($s['options'])), 'saved' => $saved, 'multiple' => $s['multiple']);
                if(!$s['visible']) continue;
                $name = 'tracyThemeSwitcherSetting[' . $key . ']';
                $out .= $s['multiple']
                    ? $this->checkboxesRow($s['label'], $name, $s['options'], $saved, $s['value'], $isOverridden)
                    : $this->selectRow($s['label'], $name, $s['options'], $saved, $s['value'], $isOverridden);
            }
            TracyThemeSwitcher::setOffered($current, $offered);
            $out .= '<input type="hidden" name="tracyThemeSwitcherTheme" value="' . $this->e($current) . '" />';
        }
        $out .= '</tbody></table>';

        $out .= '<p><input type="submit" name="tracyResetThemeSwitcher" value="Reset" /></p>';
        $out .= '</form>';

        $out .= '
        <script' . TracyDebugger::getNonceAttr() . '>
            (function() {
                var form = document.querySelector("form[name=themeSwitcherPanel]");
                if(!form) return;
                function submitOnly(keep) {
                    form.querySelectorAll("select, input[data-multi-value]").forEach(function(el) {
                        if(el !== keep) el.disabled = true;
                    });
                    form.submit();
                }
                function checkedValues(row) {
                    return Array.prototype.map.call(row.querySelectorAll("input[type=checkbox]:checked"), function(cb) {
                        return cb.value;
                    }).join(",");
                }
                form.querySelectorAll("select").forEach(function(select) {
                    select.addEventListener("change", function() { submitOnly(this); });
                });
                form.querySelectorAll("tr[data-multi]").forEach(function(row) {
                    var hidden = row.querySelector("input[data-multi-value]");
                    row.querySelectorAll("input[type=checkbox]").forEach(function(cb) {
                        cb.addEventListener("change", function() {
                            hidden.value = checkedValues(row);
                            submitOnly(hidden);
                        });
                    });
                });
                form.querySelectorAll("button[data-saved]").forEach(function(btn) {
                    btn.addEventListener("click", function() {
                        var row = this.closest("tr");
                        var field = row.querySelector("select") || row.querySelector("input[data-multi-value]");
                        field.value = this.getAttribute("data-saved");
                        submitOnly(field);
                    });
                });
            })();
        </script>';

        return $this->closePanel($out, $this->name);
    }

    protected function e($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    protected function labelCell($label) {
        return '<td style="vertical-align:middle; min-width:9em; max-width:16em">' . $this->e($label) . '</td>';
    }

    /**
     * The undo button of an overridden setting: restores its saved value
     */
    protected function restoreButton($savedValue, $savedLabel) {
        $title = $this->e('Back to saved: ' . $savedLabel);
        return '<button type="button" data-saved="' . $this->e($savedValue) . '" title="' . $title . '" aria-label="' . $title . '" style="cursor:pointer; padding:0 !important; line-height:0 !important; background:none !important; border:0 !important; flex:none">'
            . '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="' . TracyDebugger::COLOR_WARN . '" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14l-4-4l4-4"/><path d="M5 10h11a4 4 0 1 1 0 8h-1"/></svg>'
            . '</button>';
    }

    /**
     * @param array $options value => ['short' => ..., 'full' => ...]
     */
    protected function selectRow($label, $name, array $options, $savedValue, $currentValue, $isOverridden) {
        $savedValue = (string) $savedValue;
        $restore = $isOverridden && isset($options[$savedValue]);
        $style = 'width:100% !important; max-width:24em; min-width:0';
        if($isOverridden) $style .= '; outline:2px solid ' . TracyDebugger::COLOR_WARN;
        $out = '<tr>' . $this->labelCell($label) . '<td><div style="display:flex; align-items:center; gap:6px">';
        $out .= '<select name="' . $this->e($name) . '" aria-label="' . $this->e($label) . '" style="' . $style . '">';
        foreach($options as $value => $optionLabel) {
            $value = (string) $value;
            $out .= '<option value="' . $this->e($value) . '"' . ($value === (string) $currentValue ? ' selected' : '')
                . ($optionLabel['full'] !== $optionLabel['short'] ? ' title="' . $this->e($optionLabel['full']) . '"' : '') . '>'
                . ($value === $savedValue ? '● ' : '') . $this->e($optionLabel['short']) . '</option>';
        }
        $out .= '</select>';
        if($restore) $out .= $this->restoreButton($savedValue, $options[$savedValue]['full']);
        $out .= '</div></td></tr>';
        return $out;
    }

    /**
     * @param array $options value => ['short' => ..., 'full' => ...]
     */
    protected function checkboxesRow($label, $name, array $options, $savedValue, $currentValue, $isOverridden) {
        $saved = $savedValue === '' ? array() : explode(',', $savedValue);
        $current = $currentValue === '' ? array() : explode(',', $currentValue);
        $style = 'display:flex; flex-direction:column; gap:2px; padding:2px 4px; max-width:24em';
        if($isOverridden) $style .= '; outline:2px solid ' . TracyDebugger::COLOR_WARN;
        $out = '<tr data-multi>' . $this->labelCell($label) . '<td><div style="display:flex; align-items:center; gap:6px">';
        $out .= '<input type="hidden" data-multi-value name="' . $this->e($name) . '" value="' . $this->e($currentValue) . '" />';
        $out .= '<div style="' . $style . '">';
        foreach($options as $value => $optionLabel) {
            $value = (string) $value;
            $out .= '<label title="' . $this->e($optionLabel['full']) . '">'
                . '<input type="checkbox" value="' . $this->e($value) . '"' . (in_array($value, $current, true) ? ' checked' : '') . ' /> '
                . (in_array($value, $saved, true) ? '● ' : '') . $this->e($optionLabel['short']) . '</label>';
        }
        $out .= '</div>';
        if($isOverridden) {
            $savedLabels = array();
            foreach($saved as $value) $savedLabels[] = isset($options[$value]) ? $options[$value]['short'] : $value;
            $out .= $this->restoreButton($savedValue, count($savedLabels) ? implode(', ', $savedLabels) : 'none');
        }
        $out .= '</div></td></tr>';
        return $out;
    }

}
