// Tracy 2.13+ renders the bar and its panels in a shadow root, which document.getElementById() etc don't search, and
// where a listener on document gets the <tracy-bar> element as e.target. tracyDoc looks in the shadow root and then in
// the page; tracyTarget() returns the element the event really happened on. With older cores there is no shadow root,
// so tracyDoc is just document.
window.tracyDoc = !(window.Tracy && Tracy.adoptStyleSheets) ? document : (function() {
    function all(selector) {
        var found = Tracy.Debug.shadow ? Array.from(Tracy.Debug.shadow.querySelectorAll(selector)) : [];
        return found.concat(Array.from(document.querySelectorAll(selector)));
    }
    return {
        getElementById: function(id) {
            return (Tracy.Debug.shadow && Tracy.Debug.shadow.getElementById(id)) || document.getElementById(id);
        },
        querySelector: function(selector) {
            return (Tracy.Debug.shadow && Tracy.Debug.shadow.querySelector(selector)) || document.querySelector(selector);
        },
        querySelectorAll: all,
        getElementsByClassName: function(name) { return all('.' + CSS.escape(name)); },
        getElementsByName: function(name) { return all('[name="' + CSS.escape(name) + '"]'); }
    };
})();
window.tracyTarget = function(e) {
    return (e.composedPath && e.composedPath()[0]) || e.target;
};

// Pages that enforce Trusted Types (require-trusted-types-for 'script') refuse plain strings at innerHTML, script
// text, and script URLs. TracyDebugger's own markup goes through Tracy's 'tracy' policy where the bundled core has
// one, and stays a plain string otherwise.
window.tracyTrusted = (window.Tracy && Tracy.trusted) || {
    html: function(s) { return s; },
    script: function(s) { return s; },
    scriptURL: function(s) { return s; }
};

// Panels aren't laid out for a window of their own, so styles.css hides the button that opens one. Tracy also opens
// one on Shift+click of a bar tab, and reopens one where a panel was last left in a window; refusing here makes
// Tracy float the panel instead in both cases.
if(window.Tracy && Tracy.DebugPanel) {
    Tracy.DebugPanel.prototype.toWindow = function() {
        return false;
    };
}

// Tracy 2.13+ shows the bar and its panels together as a popover, in the browser's top layer, which covers everything
// in the page whatever its z-index. That's right for the bar, but panels would cover eg. the admin's dropdown menus, so
// make only the bar a popover and let the "Starting z-index for panels" setting decide what the panels cover.
if(window.Tracy && Tracy.Debug && Tracy.adoptStyleSheets) {
    (function() {
        var init = Tracy.Debug.init;
        Tracy.Debug.init = function() {
            var result = init.apply(this, arguments);
            var host = Tracy.Debug.host;
            var bar = Tracy.Debug.bar && Tracy.Debug.bar.elem;
            if(host && bar && host.popover) {
                // this also takes the element out of the top layer; Tracy's inline display: block keeps it visible
                host.removeAttribute('popover');
                bar.popover = 'manual';
                bar.showPopover();
            }
            return result;
        };
    })();
}

// Overlay scrollbars (hidden or thin until hovered, eg. macOS, or Chrome/Firefox overlay scrollbars) take no layout
// width, so a bar pinned to the right edge ends up underneath the page's vertical scrollbar. Flag that case on <html>
// so the bar's position CSS can keep it clear of the scrollbar.
(function() {
    var de = document.documentElement;
    function update() {
        var overflowY = getComputedStyle(de).overflowY;
        var overlay = overflowY !== 'hidden' && overflowY !== 'clip' &&
            de.scrollHeight > de.clientHeight && window.innerWidth - de.clientWidth <= 1;
        de.classList.toggle('tracy-overlay-scrollbar', overlay);
        // CSS in the shadow root can't see <html>
        if(window.Tracy && Tracy.Debug && Tracy.Debug.host) Tracy.Debug.host.classList.toggle('tracy-overlay-scrollbar', overlay);
    }
    update();
    window.addEventListener('resize', update);
    window.addEventListener('load', update);
    window.tracyDebuggerUpdateScrollbar = update;
    if(window.ResizeObserver && document.body) new ResizeObserver(update).observe(document.body);
})();

// Panel markup can contain <style> elements without a nonce, and Tracy before 2.12.4 inserts it with innerHTML,
// so a CSP without 'unsafe-inline' blocks them. Add the bar script's nonce to them before Tracy
// inserts the markup: the initial panels, AJAX and redirect bars, and lazily loaded panels.
(function() {
    var nonce = document.currentScript && (document.currentScript.nonce || document.currentScript.getAttribute('nonce'));
    if(!nonce || !window.Tracy || !Tracy.Debug || !Tracy.DebugPanel || Tracy.createFragment) return;

    function addNonces(html) {
        if(typeof html !== 'string' || html.indexOf('<style') === -1) return html;
        var el = document.createElement('div');
        el.innerHTML = tracyTrusted.html(html);
        el.querySelectorAll('style').forEach(function(style) {
            style.setAttribute('nonce', nonce);
        });
        return el.innerHTML;
    }

    var init = Tracy.Debug.init;
    Tracy.Debug.init = function(content) {
        return init.call(this, addNonces(content));
    };

    var loadAjax = Tracy.Debug.loadAjax;
    Tracy.Debug.loadAjax = function(content) {
        if(content) {
            content.panels = addNonces(content.panels);
            content.bar = addNonces(content.bar);
        }
        return loadAjax.call(this, content);
    };

    var panelInit = Tracy.DebugPanel.prototype.init;
    Tracy.DebugPanel.prototype.init = function() {
        if(this.elem && this.elem.dataset.tracyContent) {
            this.elem.dataset.tracyContent = addNonces(this.elem.dataset.tracyContent);
        }
        return panelInit.apply(this, arguments);
    };

    // the BlueScreen for an AJAX request, a redirect, or the Tracy Exceptions panel
    if(Tracy.BlueScreen && Tracy.BlueScreen.loadAjax) {
        var bsLoadAjax = Tracy.BlueScreen.loadAjax;
        Tracy.BlueScreen.loadAjax = function(content) {
            return bsLoadAjax.call(this, addNonces(content));
        };
    }
})();

// Run code once Tracy has built the bar, or once a panel's content is in the page, rather than polling for
// their elements on every animation frame: a popup window or a page whose panel is never opened would
// otherwise poll for as long as it stays open
(function() {
    var barCallbacks = [];
    var panelCallbacks = {};

    window.tracyDebuggerOnBar = function(fn) {
        if(tracyDoc.getElementById('tracy-debug-bar')) fn();
        else barCallbacks.push(fn);
    };

    window.tracyDebuggerOnPanelInit = function(panelId, fn) {
        (panelCallbacks[panelId] = panelCallbacks[panelId] || []).push(fn);
    };

    if(!window.Tracy || !Tracy.Debug || !Tracy.DebugPanel) return;

    // callbacks run even when Tracy's init throws partway (e.g. on a corrupt panel position in localStorage)
    var debugInit = Tracy.Debug.init;
    Tracy.Debug.init = function() {
        try {
            return debugInit.apply(this, arguments);
        }
        finally {
            if(tracyDoc.getElementById('tracy-debug-bar')) barCallbacks.splice(0).forEach(function(fn) { fn(); });
        }
    };

    var panelInit = Tracy.DebugPanel.prototype.init;
    Tracy.DebugPanel.prototype.init = function() {
        try {
            return panelInit.apply(this, arguments);
        }
        finally {
            var callbacks = this.elem && panelCallbacks[this.elem.id];
            if(callbacks) callbacks.splice(0).forEach(function(fn) { fn(); });
        }
    };
})();

// Tracy's reset.css clears color and background on every hovered element in the bar, panels and
// BlueScreen ("tracy-div:not(a b) *:hover") before 2.13, which beats many of our panel styles and the Ace
// editor theme (its background turns transparent while hovered). Narrow it to the direct children
// of tracy-div in each Tracy stylesheet, including those an AJAX BlueScreen adds later. A <style>
// that is moved in the document gets a new stylesheet built from its text, which undoes the change,
// so it's made again whenever <head>'s children change (an admin theme can reorder them).
(function() {
    if(window.Tracy && Tracy.adoptStyleSheets) return;

    function narrowHoverReset() {
        document.querySelectorAll('style.tracy-debug').forEach(function(style) {
            if(!style.sheet) return;
            Array.prototype.forEach.call(style.sheet.cssRules, function(rule) {
                if(rule.selectorText && /^tracy-div:not\(a b\) (\*)?:hover$/.test(rule.selectorText)) {
                    rule.selectorText = 'tracy-div:not(a b) > *:hover';
                }
            });
        });
    }
    narrowHoverReset();

    if(window.MutationObserver && document.head) {
        new MutationObserver(narrowHoverReset).observe(document.head, {childList: true});
    }

    if(window.Tracy && Tracy.BlueScreen && Tracy.BlueScreen.loadAjax) {
        var bsLoadAjax = Tracy.BlueScreen.loadAjax;
        Tracy.BlueScreen.loadAjax = function() {
            var result = bsLoadAjax.apply(this, arguments);
            narrowHoverReset();
            return result;
        };
    }
})();

// Tracy puts a dump's "file and line" link at the top of the dump, ending in a pin emoji. Move it
// below the dump, without the emoji, followed by the file's path as Tracy's Helpers::editorLink()
// shows it. Runs wherever Tracy initializes dumps: the page, panels, popups, AJAX BlueScreens,
// and our Console and Dumps Recorder.
(function() {
    if(!window.Tracy || !Tracy.Dumper || !Tracy.Dumper.init) return;

    // the file in the link's editor URL has the editor mapping applied (Debugger::$editorMapping),
    // which is what editorLink() shows; find it by matching the URL against the editor URL
    // templates TracyDebugger can set Debugger::$editor to
    function mappedFile(href, file) {
        var templates = window.TracyDebuggerEditorTemplates || [];
        for(var i = 0; i < templates.length; i++) {
            if(!templates[i] || templates[i].indexOf('%file') === -1) continue;
            var pattern = templates[i].replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
                .replace('%file', '([\\w.~%-]+)')
                .replace(/%line/g, '\\d+')
                .replace(/%action/g, '\\w*')
                .replace(/%(search|replace)/g, '[^&]*');
            var match = new RegExp('^' + pattern + '$').exec(href);
            if(match) {
                try {
                    return decodeURIComponent(match[1]);
                }
                catch(e) {}
            }
        }
        return file;
    }

    function editorLink(href, file, line) {
        var shown = mappedFile(href, file);
        if(!href || href === '#') {
            var span = document.createElement('span');
            span.textContent = shown + ':' + line;
            return span;
        }
        var separator = shown.indexOf('\\') !== -1 && shown.indexOf('/') === -1 ? '\\' : '/';
        var parts = shown.replace(/\\/g, '/').split('/');
        var name = parts.pop();
        while(parts.length && name.length < 50) {
            name = parts.pop() + '/' + name;
        }
        name = (parts.length ? '.../' : '') + name;
        var slash = name.lastIndexOf('/');
        var link = document.createElement('a');
        link.setAttribute('href', href);
        link.title = file + ':' + line;
        link.className = 'tracy-editor';
        link.appendChild(document.createTextNode((slash === -1 ? '.' + separator : name.slice(0, slash + 1).replace(/\//g, separator))));
        var b = document.createElement('b');
        b.textContent = name.slice(slash + 1);
        link.appendChild(b);
        link.appendChild(document.createTextNode(':' + line));
        return link;
    }

    function moveDumpLocations(context) {
        (context || document).querySelectorAll('pre.tracy-dump > a.tracy-dump-location').forEach(function(location) {
            var match = /^in file ([\s\S]*) on line (\d+)/.exec(location.title);
            if(!match) return;
            var pre = location.parentNode;
            var last = location.lastChild;
            if(last && last.nodeType === 3) last.nodeValue = last.nodeValue.replace(/\s*📍\s*$/, '');

            var container = document.createElement('div');
            container.className = 'tracy-dump-location-container';
            container.appendChild(location);
            container.appendChild(document.createTextNode('  '));
            var path = document.createElement('span');
            path.className = 'tracy-dump-location tracy-dump-location-path';
            path.appendChild(editorLink(location.getAttribute('href'), match[1], match[2]));
            container.appendChild(path);
            pre.parentNode.insertBefore(container, pre.nextSibling);
        });
    }

    var dumperInit = Tracy.Dumper.init;
    Tracy.Dumper.init = function(context) {
        var result = dumperInit.apply(this, arguments);
        moveDumpLocations(context);
        return result;
    };
})();

function tracyResizePanel(panel) {
    panel = tracyDoc.getElementById("tracy-debug-panel-ProcessWire-" + panel);

    let vw = Math.max(document.documentElement.clientWidth || 0, window.innerWidth || 0)
    let vh = Math.max(document.documentElement.clientHeight || 0, window.innerHeight || 0)

    var maxPanelWidth = (window.clientHeight < window.scrollHeight ? (vw - 15) : vw) + 'px';
    var maxPanelHeight = (vh - 44) + 'px';

    if(panel.style.width == maxPanelWidth && panel.style.height == maxPanelHeight) {
        // back to how it was before; if it was already maximized when the page loaded, that's the panel's default size
        var before = panel.tracyBeforeMaximize || {resized: false, width: '', height: ''};
        delete panel.tracyBeforeMaximize;
        panel.classList.toggle('tracy-panel-resized', before.resized);
        panel.style.width = before.width;
        panel.style.height = before.height;
        if(before.left !== undefined) {
            panel.style.left = before.left;
            panel.style.top = before.top;
        }
        // keeps it inside the window, which may have changed size
        window.Tracy.Debug.panels[panel.id].reposition();
    }
    else {
        // a panel that hasn't been resized gets its size from CSS that the tracy-panel-resized class turns off, so
        // remember that it has no size of its own rather than measuring it
        panel.tracyBeforeMaximize = {
            resized: panel.classList.contains('tracy-panel-resized'),
            width: panel.style.width,
            height: panel.style.height,
            left: panel.style.left,
            top: panel.style.top
        };
        panel.classList.add('tracy-panel-resized');
        panel.style.left = '0px';
        panel.style.width = maxPanelWidth;
        panel.style.top = '0px';
        panel.style.height = maxPanelHeight;
    }
}

function tracyClosePanel(panel) {
    localStorage.setItem("remove-tracy-debug-panel-ProcessWire-" + panel + "Panel", 1);
}

// Clickable spans/icons in the bar and panels are marked role="button" tabindex="0"; give them the keys a real
// button has, so Enter or Space fires their click handlers.
document.addEventListener('keydown', function(e) {
    if(e.key !== 'Enter' && e.key !== ' ') return;
    var el = tracyTarget(e);
    if(!el || !el.matches || !el.matches('#tracy-debug [role="button"]:not(a):not(button)')) return;
    e.preventDefault();
    el.click();
});

// Delegated listeners for data-attribute-driven actions (replaces inline handlers)
document.addEventListener('click', function(e) {
    var target = tracyTarget(e);
    if(!target.closest) return;
    var el = target.closest('[data-tracy-resize]');
    if(el) {
        e.preventDefault();
        tracyResizePanel(el.getAttribute('data-tracy-resize'));
        return;
    }
    el = target.closest('[data-tracy-close]');
    if(el) {
        tracyClosePanel(el.getAttribute('data-tracy-close'));
        return;
    }
    el = target.closest('[data-tracy-filterbox-clear]');
    if(el) {
        var input = el.parentElement.querySelector('input');
        input.getFilterBox().clearFilterBox();
        input.focus();
        return;
    }
    el = target.closest('[data-dumps-toggle]');
    if(el) {
        tracyDumpsToggler(el, el.getAttribute('data-dumps-toggle') === 'expand');
        return;
    }
    el = target.closest('[data-dump-type]');
    if(el) {
        e.preventDefault();
        toggleDumpType(el, el.getAttribute('data-dump-type'), el.getAttribute('data-dump-class-ext'));
        return;
    }
    el = target.closest('[data-raw-file-editor-code]');
    if(el && typeof tracyFileEditor !== 'undefined') {
        tracyFileEditor.getRawFileEditorCode();
        return;
    }
}, true);

// a submit event doesn't leave the shadow root, so it needs a listener there
function tracyConfirmSubmit(e) {
    if(!e.target.closest || !e.target.closest('.tracy-panel')) return;
    var confirm_msg = e.target.getAttribute('data-confirm');
    if(confirm_msg) {
        if(!confirm(confirm_msg)) {
            e.preventDefault();
        }
    }
}
document.addEventListener('submit', tracyConfirmSubmit);
window.tracyDebuggerOnBar(function() {
    if(!Tracy.Debug.shadow) return;
    Tracy.Debug.shadow.addEventListener('submit', tracyConfirmSubmit);
    // Tracy 2.13+ captures the pointer on a panel's <h1> to drag it, which sends clicks on anything inside to the <h1>
    Tracy.Debug.shadow.addEventListener('pointerdown', function(e) {
        if(e.target.closest('h1 a, h1 button, h1 input, h1 select, h1 [role="button"]')) e.stopPropagation();
    }, true);
    window.tracyDebuggerUpdateScrollbar();
});

// panel rollup thanks to @tpr / @rolandtoth
// jQuery .on() equivalent
var filterEventHandler = function (selector, callback) {
    return (!callback || !callback.call) ? null : function (e) {
        var target = tracyTarget(e);
        while (target && target.parentElement && target.parentElement.querySelectorAll) {
            var elms = target.parentElement.querySelectorAll(selector);
            for (var i = 0; i < elms.length; i++) {
                if (elms[i] === target) {
                    e.filterdTarget = elms[i];
                    callback.call(elms[i], e);
                    return;
                }
            }
            target = target.parentElement;
        }
    };
};

// toggle rollup state on double click
document.addEventListener("dblclick", filterEventHandler(".tracy-panel h1", function (e) {
    e.filterdTarget.parentElement.classList.toggle("tracy-mode-rollup");
}));

// remove rolled up state on closing the panel
document.addEventListener("mouseup", filterEventHandler(".tracy-panel.tracy-mode-rollup [rel=\'close\']", function (e) {
    e.filterdTarget.parentElement.parentElement.classList.remove("tracy-mode-rollup");
}));

// hide rolled up panels to allow Tracy to save their position correctly
window.addEventListener("beforeunload", function () {
    var $rollupPanels = tracyDoc.querySelectorAll(".tracy-mode-rollup");

    if($rollupPanels.length) {
        for(var i = 0; i < $rollupPanels.length; i++) {
            $rollupPanels[i].style.visibility = "hidden";
            $rollupPanels[i].classList.remove("tracy-mode-rollup");
        }
    }
 });

var toggleDumpType = function(el, type, classExt) {
    var dumpTabs = tracyDoc.getElementsByClassName('tracyDumpTabs_' + classExt);
    [].forEach.call(dumpTabs, function (tab) {
        var tabContentEl = tracyDoc.getElementById(tab.id);
        var toggleableParent = tabContentEl.querySelector('.tracy-toggle');
        if(tab.id.indexOf(type) === -1) {
            if(toggleableParent) window.Tracy.Toggle.toggle(toggleableParent, false);
            tracyDoc.getElementById(tab.id.replace('_', 'Tab_')).classList.remove('active');
            tabContentEl.style.display = "none";
        }
        else {
            if(toggleableParent) window.Tracy.Toggle.toggle(toggleableParent);
            tracyDoc.getElementById(tab.id.replace('_', 'Tab_')).classList.add('active');
            tabContentEl.style.display = "block";
        }
    });
    window.Tracy.Debug.panels[el.closest('.tracy-panel').id].reposition();
}

function tracyDumpsToggler(el, show) {
    var i=0;
    [].forEach.call(el.parentElement.querySelectorAll('.tracy-toggle'), function(item) {
        if(i>0 || i==0 && item.classList.contains('tracy-collapsed')) window.Tracy.Toggle.toggle(item, show);
        i++;
    });
};

(function() {
    if(window.__tracyMdCopyHandlerInstalled) return;
    window.__tracyMdCopyHandlerInstalled = true;

    function tracyMdDoCopy(btn, md) {
        var origChildren = [];
        for(var i = 0; i < btn.childNodes.length; i++) origChildren.push(btn.childNodes[i]);
        var done = function(ok) {
            while(btn.firstChild) btn.removeChild(btn.firstChild);
            var svgNS = 'http://www.w3.org/2000/svg';
            var icon = document.createElementNS(svgNS, 'svg');
            icon.setAttribute('width', '14');
            icon.setAttribute('height', '14');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('fill', 'none');
            icon.setAttribute('stroke', ok ? '#4CAF50' : '#CD1818');
            icon.setAttribute('stroke-width', '3');
            icon.setAttribute('stroke-linecap', 'round');
            icon.setAttribute('stroke-linejoin', 'round');
            var p = document.createElementNS(svgNS, 'path');
            p.setAttribute('d', ok ? 'M5 13 L10 18 L19 6' : 'M6 6 L18 18 M6 18 L18 6');
            icon.appendChild(p);
            btn.appendChild(icon);
            setTimeout(function() {
                while(btn.firstChild) btn.removeChild(btn.firstChild);
                for(var j = 0; j < origChildren.length; j++) btn.appendChild(origChildren[j]);
            }, 1200);
        };
        if(navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
            navigator.clipboard.writeText(md).then(function() { done(true); }, function(err) { console.error('tracy md-copy: clipboard write rejected', err); done(false); });
        } else {
            var ta = document.createElement('textarea');
            ta.value = md;
            ta.style.cssText = 'position:fixed;opacity:0';
            document.body.appendChild(ta);
            ta.select();
            try { done(document.execCommand('copy')); } catch(err) { console.error('tracy md-copy: execCommand failed', err); done(false); }
            document.body.removeChild(ta);
        }
    }

    function tracyIsInlineSource(s) {
        return !s.closest('#tracy-debug') && !s.closest('.tracy-panel');
    }

    function tracyInlineSources() {
        var all = tracyDoc.querySelectorAll('[data-tracy-md-source]');
        var out = [];
        for(var i = 0; i < all.length; i++) {
            if(tracyIsInlineSource(all[i])) out.push(all[i]);
        }
        return out;
    }

    function tracyScopeSources(btn) {
        if(btn.hasAttribute('data-tracy-page-dumps')) return tracyInlineSources();
        var panel = btn.closest('.tracy-panel');
        var root = panel || tracyDoc;
        return Array.prototype.slice.call(root.querySelectorAll('[data-tracy-md-source]'));
    }

    function tracyDumpTitle(source) {
        var panel = source.closest('.tracy-DumpPanel');
        if(panel) {
            var h2 = panel.querySelector(':scope > h2');
            if(h2) return h2.textContent.trim();
        }
        var entries = source.closest('#tracyDumpEntries');
        if(entries) {
            var node = source;
            while(node && node.parentElement !== entries) node = node.parentElement;
            if(node) {
                var prev = node.previousElementSibling;
                if(prev && prev.tagName === 'H2') return prev.textContent.trim();
            }
        }
        return '';
    }

    function tracyBuildMarkdown(sources) {
        var parts = [];
        for(var i = 0; i < sources.length; i++) {
            var text;
            try { text = JSON.parse(sources[i].textContent); } catch(err) { continue; }
            if(text == null || text === '') continue;
            var title = tracyDumpTitle(sources[i]);
            parts.push(title ? '## ' + title + '\n\n' + text : text);
        }
        return parts.join('\n\n');
    }

    document.addEventListener('click', function(e) {
        var target = tracyTarget(e);
        if(!target.closest) return;
        var allBtn = target.closest('[data-tracy-md-copy-all]');
        if(allBtn) {
            e.preventDefault();
            e.stopPropagation();
            var md = tracyBuildMarkdown(tracyScopeSources(allBtn));
            if(md === '') return;
            tracyMdDoCopy(allBtn, md);
            return;
        }
        var btn = target.closest('[data-tracy-md-copy]');
        if(!btn) return;
        e.preventDefault();
        e.stopPropagation();
        var src = btn.parentElement && btn.parentElement.querySelector('[data-tracy-md-source]');
        if(!src) return;
        var md2;
        try { md2 = JSON.parse(src.textContent); } catch(err) { console.error('tracy md-copy: JSON parse failed', err); return; }
        var title2 = tracyDumpTitle(src);
        if(title2) md2 = '## ' + title2 + '\n\n' + md2;
        tracyMdDoCopy(btn, md2);
    }, true);

    function tracyCopyAllBar(extraClass, pageScoped) {
        var icon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>';
        var bar = document.createElement('div');
        bar.className = 'tracy-md-copy-all-bar' + (extraClass ? ' ' + extraClass : '');
        bar.innerHTML = tracyTrusted.html('<button type="button" data-tracy-md-copy-all' + (pageScoped ? ' data-tracy-page-dumps' : '') + ' class="tracy-md-copy-all-btn" title="Copy all dumps as plaintext for an AI agent">' + icon + '<span>Copy all</span></button>');
        return bar;
    }

    function tracyInstallPageCopyAll() {
        var inline = tracyInlineSources();
        if(inline.length < 2) return;
        if(tracyDoc.querySelector('[data-tracy-md-copy-all][data-tracy-page-dumps]')) return;
        var last = inline[inline.length - 1];
        var block = last.closest('.tracy-inner') || last.closest('.tracy-DumpPanel') || last;
        if(!block || !block.parentNode) return;
        block.parentNode.insertBefore(tracyCopyAllBar('tracy-md-copy-all-page', true), block.nextSibling);
    }

    function tracyInstallConsoleCopyAll() {
        var rd = tracyDoc.getElementById('tracyConsoleResult');
        if(rd) {
            tracyAttachConsoleCopyAll(rd);
            return;
        }
        window.tracyDebuggerOnPanelInit('tracy-debug-panel-ProcessWire-ConsolePanel', function() {
            var found = tracyDoc.getElementById('tracyConsoleResult');
            if(found) tracyAttachConsoleCopyAll(found);
        });
    }

    // A node is console "chrome" (not user-echoed output): a dump/error block
    // (carries a [data-tracy-md-source]), the metrics footer, or the download banner.
    function tracyIsConsoleChrome(node) {
        if(node.nodeType !== 1) return false;
        if(node.classList && (node.classList.contains('tracyConsoleMetrics') || node.classList.contains('tracy-console-download-banner'))) return true;
        if(node.hasAttribute && node.hasAttribute('data-tracy-md-source')) return true;
        if(node.querySelector && node.querySelector('[data-tracy-md-source]')) return true;
        return false;
    }

    // Wrap a contiguous run of echoed nodes in a copy-enabled container: a
    // [data-tracy-md-copy] button plus a synthesized [data-tracy-md-source]
    // payload, so the existing per-item handler and "Copy all" pick it up.
    function tracyWrapEchoGroup(run, group) {
        var wrap = document.createElement('div');
        wrap.className = 'tracy-console-echo';
        wrap.style.position = 'relative';
        run.insertBefore(wrap, group[0]);
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.setAttribute('data-tracy-md-copy', '');
        btn.className = 'tracy-md-copy-btn';
        btn.style.cssText = 'position:absolute;top:6px;right:8px;padding:0;line-height:0;cursor:pointer;background:transparent;border:0;color:#888;opacity:0.6;z-index:1;';
        btn.title = 'Copy this output as plaintext for an AI agent';
        btn.innerHTML = tracyTrusted.html('<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>');
        wrap.appendChild(btn);
        var text = '';
        for(var i = 0; i < group.length; i++) {
            text += (group[i].textContent || '');
            wrap.appendChild(group[i]);
        }
        var src = document.createElement('script');
        src.type = 'application/json';
        src.setAttribute('data-tracy-md-source', '');
        src.textContent = tracyTrusted.script(JSON.stringify(text.trim()));
        wrap.appendChild(src);
    }

    // For each un-processed console result-run, group contiguous echoed nodes
    // (everything that isn't chrome) and wrap each non-empty group. Idempotent
    // via the per-run data-tracy-echo-wrapped flag.
    function tracyWrapConsoleEchoes(rd) {
        var runs = rd.querySelectorAll('[id^="tracyConsoleResult_"]');
        for(var r = 0; r < runs.length; r++) {
            var run = runs[r];
            if(run.getAttribute('data-tracy-echo-wrapped')) continue;
            run.setAttribute('data-tracy-echo-wrapped', '1');
            var nodes = Array.prototype.slice.call(run.childNodes);
            var group = [];
            for(var n = 0; n < nodes.length; n++) {
                var node = nodes[n];
                if(node.nodeType === 8) continue;
                if(tracyIsConsoleChrome(node)) {
                    tracyFlushEchoGroup(run, group);
                    group = [];
                    continue;
                }
                group.push(node);
            }
            tracyFlushEchoGroup(run, group);
        }
    }

    function tracyFlushEchoGroup(run, group) {
        if(!group.length) return;
        var text = '';
        for(var i = 0; i < group.length; i++) text += (group[i].textContent || '');
        if(text.trim() !== '') tracyWrapEchoGroup(run, group);
    }

    function tracyEnsureConsoleCopyAll() {
        var rd = tracyDoc.getElementById('tracyConsoleResult');
        if(!rd) return;
        tracyWrapConsoleEchoes(rd);
        var existing = rd.querySelector('.tracy-md-copy-all-console');
        var count = rd.querySelectorAll('[data-tracy-md-source]').length;
        if(count >= 2) {
            if(existing) rd.appendChild(existing);
            else rd.appendChild(tracyCopyAllBar('tracy-md-copy-all-console', false));
        } else if(existing) {
            existing.parentNode.removeChild(existing);
        }
    }
    window.tracyEnsureConsoleCopyAll = tracyEnsureConsoleCopyAll;

    function tracyAttachConsoleCopyAll(rd) {
        var obs = new MutationObserver(function() {
            obs.disconnect();
            tracyEnsureConsoleCopyAll();
            obs.observe(rd, { childList: true });
        });
        obs.observe(rd, { childList: true });
        tracyEnsureConsoleCopyAll();
    }

    function tracyInstallCopyAll() {
        tracyInstallPageCopyAll();
        tracyInstallConsoleCopyAll();
    }

    if(document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', tracyInstallCopyAll);
    } else {
        tracyInstallCopyAll();
    }
})();

// reposition panel if comment opened (for Captain Hook and API Explorer panels)
document.addEventListener("click", filterEventHandler(".comment", function (e) {
    setTimeout(function() {
        window.Tracy.Debug.panels[e.filterdTarget.closest('.tracy-panel').id].reposition();
    }, 250);
}));

// focus filterbox input for currently focused panel
document.addEventListener("keydown", function(e) {
    if(e.altKey && (e.keyCode==70||e.charCode==70)) {
        e.preventDefault();
        var focusedPanel = tracyDoc.querySelector(".tracy-focused");
        if(focusedPanel) {
            focusedPanel.querySelector("[id$='FilterBoxWrap']").querySelector("input").focus();
        }
    }
});

/*!
* Setup general FilterBox panel displays.

* @param  {FilterBox}   fbx   FilterBox instance
* @return {object}   object of displays
*/
function setupTracyPanelFilterBoxDisplays (fbx) {
	var wrapperId = "#" + fbx.getInput().parentElement.id;

	return {
        counter: {
            tag: "p",
            addTo: {
                selector: wrapperId,
                position: "append"
            },
            attrs: {
                class: "tracy-filterbox-counter"
            },
            text: function () {
	            var text = "";

	            if(fbx.getFilter() !== "") {
		            var matches = fbx.countVisible(),
		            	total = fbx.countTotal();

	                text = matches ? "<span>" + matches + "</span>/" + total : "No match";
	            }

	            return text;
            }
        },
        clearButton: {
	        tag: "span",
	        addTo: {
	            selector: wrapperId,
	            position: "append"
	        },
	        attrs: {
	            class: "tracy-filterbox-clear",
	            "data-tracy-filterbox-clear": "1",
	            "aria-hidden": "true"
	        },
	        text: function () {
	            return fbx.getFilter() ? "&times;" : "";
	        }
	    }
    };
}

/*!
* Get all of an element's parent elements up the DOM tree until a matching parent is found
* (c) 2019 Chris Ferdinandi, MIT License, https://gomakethings.com
* @param  {Node}   elem     The element
* @param  {String} parent   The selector for the parent to stop at
* @param  {String} filter   The selector to filter against [optional]
* @return {Array}           The parent elements
*/
var getParentsUntil = function (elem, parent, filter) {
    // Setup parents array
    var parents = [];

    // Get matching parent elements
    while (elem && elem.matches) {
        // If there's a parent and the element matches, break
        if (parent) {
            if (elem.matches(parent)) break;
        }

        // If there's a filter and the element matches, push it to the array
        if (filter) {
            if (elem.matches(filter)) {
                parents.push(elem);
            }
            continue;
        }

        // Otherwise, just add it to the array
        parents.push(elem);
        elem = elem.parentNode;
    }

    return parents;
};

/**
* Element.matches() polyfill (simple version)
* https://developer.mozilla.org/en-US/docs/Web/API/Element/matches#Polyfill
*/
if (!Element.prototype.matches) {
    Element.prototype.matches = Element.prototype.msMatchesSelector || Element.prototype.webkitMatchesSelector;
}
