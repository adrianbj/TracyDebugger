<?php namespace ProcessWire;

class ProcessTracyAdminer extends Process implements Module {
    public static function getModuleInfo() {
        return array(
            'title' => __('Process Tracy Adminer', __FILE__),
            'summary' => __('Adminer page for TracyDebugger.', __FILE__),
            'author' => 'Adrian Jones',
            'href' => 'https://processwire.com/talk/topic/12208-tracy-debugger/',
            'version' => '2.0.11',
            'autoload' => false,
            'singular' => true,
            'icon' => 'database',
            'requires'  => 'ProcessWire>=3.0.0, PHP>=7.1.0, TracyDebugger, ProcessTracyAdminerRenderer',
            'installs' => array('ProcessTracyAdminerRenderer'),
            'page' => array(
                'name' => 'adminer',
                'parent' => 'setup',
                'title' => 'Adminer'
            )
        );
    }

    public function ___execute() {

        // a superuser, and with "Restrict superusers" on, one with the tracy-debugger permission (as for the bar)
        if(!$this->wire('user')->isSuperuser() || (class_exists('\\ProcessWire\\TracyDebugger', false) && !TracyDebugger::adminerAllowed())) throw new Wire404Exception();

        $data = $this->wire('modules')->getModuleConfigData('TracyDebugger');

        if(isset($data['adminerStandAlone']) && $data['adminerStandAlone'] === 1) {
            return $this->wire('modules')->get('ProcessTracyAdminerRenderer')->execute();
        }
        else {
            $adminerRendererModuleId = $this->wire('modules')->getModuleID("ProcessTracyAdminerRenderer");
            $adminerRendererUrl = $this->wire('pages')->get("process=$adminerRendererModuleId")->url;
            // AdminNeo's own URLs already carry the login parameters; only a bare visit needs
            // them added, otherwise AdminNeo answers with a 302 to its auth URL first.
            $authQuery = TracyDebugger::getAdminerAuthQuery();
            $queryString = $_SERVER['QUERY_STRING'] ?? '';
            if(strpos($queryString, 'username=') === false) {
                $queryString = $authQuery . ($queryString !== '' ? '&' . $queryString : '');
            }
            $iframeSrc = $adminerRendererUrl . '?' . $queryString;

            return '
            <iframe id="adminer-iframe" src="'.htmlspecialchars($iframeSrc, ENT_QUOTES, 'UTF-8').'" style="display:block; width:100%; border: none; padding:0; margin:0;"></iframe>
            <script' . TracyDebugger::getNonceAttr() . '>
                const adminer_iframe = document.getElementById("adminer-iframe");
                const adminerRendererUrl = ' . json_encode($adminerRendererUrl) . ';
                const adminerAuthQuery = ' . json_encode($authQuery) . ';
                window.addEventListener("popstate", function (event) {
                    let search = location.search;
                    if (search.indexOf("username=") === -1) {
                        search = "?" + adminerAuthQuery + (search ? "&" + search.substring(1) : "");
                    }
                    adminer_iframe.src = adminerRendererUrl + search;
                });

                const baseUrl = window.location.href.split("?")[0];
                const allowedOrigin = new URL(window.location.href).origin;
                const serviceTitle = document.title;
                const adminneoFrame = document.getElementById("adminer-iframe");

                window.addEventListener("message", function (event) {
                    if (!event.isTrusted || event.origin !== allowedOrigin || event.source !== adminneoFrame.contentWindow) {
                        return;
                    }

                    const data = event.data;

                    if (typeof data === "object" && data.event === "adminneo-loading") {
                        const search = new URL(data.url).search;

                        document.title = `${data.title} - ${serviceTitle}`;
                        history.replaceState(null, null, baseUrl + search);
                    }
                });

                function setIframeHeight() {
                    if (!adminer_iframe) return;
                    var iframeTop = adminer_iframe.getBoundingClientRect().top + window.scrollY;
                    adminer_iframe.style.height = `calc(100vh - ${iframeTop}px)`;
                }
                window.addEventListener("load", setIframeHeight);

                // determine scrollbarWidth
                var div = document.createElement("div");
                div.style.width = "100px";
                div.style.height = "100px";
                div.style.overflow = "scroll";
                div.style.visibility = "hidden";
                document.body.appendChild(div);
                const scrollbarWidth = div.offsetWidth - div.clientWidth;
                document.body.removeChild(div);

                // move tracy debug bar to up and left to accommodate iframe scrollbars if needed
                function adjustTracyDebugBar(iframe) {
                    if (!iframe) return;

                    const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
                    if (!iframeDoc) return;

                    const body = iframeDoc.body;
                    const html = iframeDoc.documentElement;

                    const hasHorizontalScrollbar = body.scrollWidth > body.clientWidth || html.scrollWidth > html.clientWidth;
                    const hasVerticalScrollbar = body.scrollHeight > body.clientHeight || html.scrollHeight > html.clientHeight;

                    const tracyRoot = (window.Tracy && Tracy.Debug && Tracy.Debug.shadow) || document;
                    const tracyDebugBar = tracyRoot.getElementById("tracy-debug-bar");

                    if (tracyDebugBar) {
                        if (hasHorizontalScrollbar) {

                            tracyDebugBar.style.setProperty("bottom", scrollbarWidth + "px", "important");
                        }
                        else {
                            tracyDebugBar.style.removeProperty("bottom");
                        }

                        if (hasVerticalScrollbar) {
                            tracyDebugBar.style.setProperty("right", scrollbarWidth + "px", "important");
                        }
                        else {
                            tracyDebugBar.style.removeProperty("right");
                        }
                    }
                }

                function observeIframeChanges(iframe) {
                    if (!iframe) return;

                    const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
                    if (!iframeDoc) return;

                    const mutationObserver = new MutationObserver(() => adjustTracyDebugBar(iframe));
                    mutationObserver.observe(iframeDoc.body, { childList: true, subtree: true });

                    const resizeObserver = new ResizeObserver(() => adjustTracyDebugBar(iframe));
                    resizeObserver.observe(iframeDoc.documentElement);

                    iframe._tracyMutationObserver = mutationObserver;
                    iframe._tracyResizeObserver = resizeObserver;
                }

                if (adminer_iframe) {
                    adminer_iframe.onload = () => {
                        adjustTracyDebugBar(adminer_iframe);
                        observeIframeChanges(adminer_iframe);
                    };
                    window.addEventListener("resize", () => {
                        setIframeHeight();
                        adjustTracyDebugBar(adminer_iframe);
                    });
                }
            </script>

            <style>
                html, body {
                    overflow: hidden;
                }
                #pw-content-head, #pw-content-title, #pw-footer, #notices {
                    display: none;
                }
                /* extra specificity needed to beat theme rules like "#main.uk-container { padding !important }" */
                #main, #main.pw-container.uk-container, #content, #pw-content-body {
                    padding: 0 !important;
                    margin: 0 !important;
                    max-width: none !important;
                }
                /* Fallback in case automatic JS adjustment fails - 73px is the height of the standard UiKit masthead */
                #adminer-iframe {
                    height: calc(100vh - 73px);
                }
            </style>';
        }
    }

}
