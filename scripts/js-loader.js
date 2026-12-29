if(!tracyJSLoader) {
    var tracyJSLoader = {
        // the nonce of the Tracy bar script this file is bundled into
        nonce: document.currentScript ? (document.currentScript.nonce || document.currentScript.getAttribute('nonce')) : '',
        load: function(src, callback) {
            var script = document.createElement("script"),
                    loaded;
            script.src = tracyTrusted.scriptURL(src);
            if(callback) {
                script.onreadystatechange = script.onload = function() {
                    if(!loaded) {
                        tracyJSLoader.versionAceModules(src);
                        tracyJSLoader.nonceAceStyles();
                        tracyJSLoader.shadowAce();
                        callback();
                    }
                    loaded = true;
                };
            }
            document.getElementsByTagName("head")[0].appendChild(script);
        },
        // Ace loads its modes, themes, extensions, and workers itself: version their URLs the way ace.js was
        // (ace.1792537113.js or ace.js?v=5.1.6, see TracyDebugger::assetUrl()), so a CDN serves an update's copies
        versionAceModules: function(src) {
            var version = /\/ace(\.\d{10,})?\.js(\?[^#]*)?$/.exec(src);
            if(typeof ace === "undefined" || !version) return;
            ace.config.set("suffix", (version[1] || "") + ".js" + (version[2] || ""));
        },
        // Ace adds its CSS in <style> elements made with its dom.createElement(), which a CSP
        // without 'unsafe-inline' blocks; give them the nonce before any editor is created
        nonceAceStyles: function() {
            if(typeof ace === "undefined" || !tracyJSLoader.nonce || ace.tracyNonceStyles) return;
            var dom = ace.require("ace/lib/dom");
            var createElement = dom.createElement;
            dom.createElement = function(tag) {
                var el = createElement.apply(this, arguments);
                if(tag === "style") el.setAttribute("nonce", tracyJSLoader.nonce);
                return el;
            };
            ace.tracyNonceStyles = true;
        },
        // Tracy 2.13+ has the panels in a shadow root. Ace adds most of its CSS to the page's <head>, which doesn't
        // reach in there, and its popups to <body>, where they don't get the CSS of the panels' editors
        shadowAce: function() {
            var layer = window.Tracy && Tracy.Debug && Tracy.Debug.shadow && Tracy.Debug.layer;
            if(typeof ace === "undefined" || !layer || ace.tracyShadow) return;
            var dom = ace.require("ace/lib/dom");
            // Ace holds its CSS back until the first editor is created; this adds it to <head> now
            dom.useStrictCSP(false);
            document.querySelectorAll("style").forEach(function(style) {
                if(style.textContent.indexOf("sourceURL=ace/css/") !== -1) Tracy.Debug.shadow.appendChild(style.cloneNode(true));
            });
            var importCssString = dom.importCssString;
            dom.importCssString = function(css, id, target) {
                importCssString.apply(this, arguments);
                if(!target) importCssString.call(this, css, id, layer);
            };
            // the command palette, "go to line" prompt, and settings menu, which take the focus when they open
            new MutationObserver(function(mutations) {
                mutations.forEach(function(mutation) {
                    mutation.addedNodes.forEach(function(node) {
                        if(node.nodeType !== 1 || !node.querySelector(":scope > .ace_prompt_container, :scope > #ace_settingsmenu, :scope > #kbshortcutmenu")) return;
                        var focused = node.contains(document.activeElement) ? document.activeElement : null;
                        layer.appendChild(node);
                        if(focused) focused.focus();
                    });
                });
            }).observe(document.body, {childList: true});
            ace.tracyShadow = true;
        },
        shadowAcePopups: function() {
            var autocomplete = ace.tracyShadow && ace.require("ace/autocomplete");
            if(!autocomplete || autocomplete.Autocomplete.tracyShadow) return;
            var forEditor = autocomplete.Autocomplete.for;
            autocomplete.Autocomplete.for = function(editor) {
                var completer = forEditor.apply(this, arguments);
                if(Tracy.Debug.layer.contains(editor.container)) completer.parentNode = Tracy.Debug.layer;
                return completer;
            };
            autocomplete.Autocomplete.tracyShadow = true;
        }
    };
}
