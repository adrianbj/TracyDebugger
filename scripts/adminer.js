function openAdminer(queryStr) {
    var authQuery = window.AdminerAuthQuery && queryStr.indexOf("username=") === -1 ? window.AdminerAuthQuery + "&" : "";
    var url = window.AdminerRendererUrl + "?" + authQuery + queryStr;
    if(!window.Tracy.Debug.panels || !tracyDoc.getElementById("tracy-debug-panel-ProcessWire-AdminerPanel")) {
        window.requestAnimationFrame(function() { openAdminer(queryStr); });
    }
    else {
        var panel = window.Tracy.Debug.panels["tracy-debug-panel-ProcessWire-AdminerPanel"];
        if(panel.elem.dataset.tracyContent) {
            panel.init();
        }
        tracyDoc.getElementById('adminer-iframe').src = url;
        panel.toFloat();
        panel.focus();
    }
}

(function initAdminerHandler() {
    function setupAdminerClickHandler() {
        document.body.addEventListener("click", function(e) {
            const target = tracyTarget(e);
            if (target) {
                let curEl = target;
                while (curEl && curEl.tagName !== "A") {
                    curEl = curEl.parentNode;
                }

                if (curEl && curEl.href && curEl.href.indexOf("adminer://") === 0) {
                    e.preventDefault();
                    const queryStr = curEl.href.split('?')[1];
                    if (e.shiftKey) {
                        window.location = curEl.href.replace("adminer://", window.AdminerUrl);
                    } else {
                        openAdminer(queryStr);
                    }
                }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupAdminerClickHandler);
    } else {
        setupAdminerClickHandler();
    }
})();
