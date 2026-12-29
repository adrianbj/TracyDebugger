<?php namespace ProcessWire;

use Tracy\Debugger;

class MailInterceptorPanel extends BasePanel {

    protected $icon;
    protected $iconColor;
    protected $entries;
    protected $mailCount;

    public function getTab() {

        Debugger::timer('mailInterceptor');

        $items = $this->wire('session')->tracyMailItems ? $this->wire('session')->tracyMailItems : array();
        $this->mailCount = count($items);
        if($this->mailCount > 0) {
            $this->iconColor = TracyDebugger::COLOR_WARN;
            $this->entries .= '
            <div class="mail-items">
                <p>
                    <input type="submit" id="tracyClearEmails" value="Clear Emails" />
                </p><br />';

            foreach($items as $item) {

                // from @tpr - for dealing with encoded fromName which is necessary for some email clients
                if(function_exists('mb_decode_mimeheader') && mb_detect_encoding($item['fromName']) == 'ASCII') {
                    $item['fromName'] = mb_decode_mimeheader($item['fromName']);
                }

                $this->entries .= '
                <table id="mail-item" style="margin-bottom:15px !important; min-width:300px !important">
                    <thead>
                        <tr>
                            <th colspan="2"><strong>'.$this->e($item['subject']).'</strong></th>
                        </tr>
                    </thead>
                    <tbody>';

                        $this->entries .= "
                        <tr><td>Sent</td><td>".date('Y-m-d H:i:s', $item['timestamp'])."</td></tr>
                        <tr><td>To</td><td>".$this->formatEmailAddress($item['to'], $item['toName'])."</td></tr>" .
                        ($item['cc'] ? "<tr><td>Cc</td><td>".$this->formatEmailAddress($item['cc'], $item['ccName'])."</td></tr>" : "") .
                        ($item['bcc'] ? "<tr><td>Bcc</td><td>".$this->formatEmailAddress($item['bcc'], null)."</td></tr>" : "") . "
                        <tr><td>From</td><td>".$this->e($item['fromName']) . ' &lt;' . $this->e($item['from'])."&gt;</td></tr>" .
                        ($item['attachments'] ? "<tr><td>Attachments</td><td>".$this->formatAttachments($item['attachments'])."</td></tr>" : "") . "
                        <tr>
                            <td colspan='2'>
                                <div style='position: relative; padding-top: 22px;'>";
                                    if($item['body']) {
                                        $this->entries .= "
                                        <a href='#' rel='#text-body' style='font-size:12px !important; position: absolute; left:0; top:3px;' class='tracy-toggle tracy-collapsed'>Text</a>
                                        <div id='text-body' class='tracy-section tracy-collapsed'>".($item['body'] ? nl2br($this->e($item['body'])) : "Ø")."</div>";
                                    }
                                    if($item['bodyHTML']) {
                                        $this->entries .= "
                                        <a href='#' rel='#html-body' style='font-size:12px !important; position: absolute; left:56px; top:3px;' class='tracy-toggle tracy-collapsed'>HTML</a>
                                        <div id='html-body' class='tracy-section tracy-collapsed'><a href='#' class='tracy-mail-load-remote' data-srcdoc=\"".$this->e('<base target="_blank">' . $item['bodyHTML'])."\" style='font-size:12px !important; display:block; margin-bottom:4px'>Load remote images and styles</a><iframe title=\"HTML email body\" sandbox=\"allow-popups allow-popups-to-escape-sandbox\" srcdoc=\"".$this->e('<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data: cid:; font-src data:; media-src data:"><base target="_blank">' . $item['bodyHTML'])."\" style='width:100%; min-width:500px; height:400px; border:0; background:#fff; resize:vertical'></iframe></div>
                                        <a href='#' rel='#source-body' style='font-size:12px !important; position: absolute; left:120px; top:3px;' class='tracy-toggle tracy-collapsed'>Source</a>
                                        <div id='source-body' class='tracy-section tracy-collapsed'><pre style='max-width: 800px; white-space: normal;'>".htmlentities($item['bodyHTML'])."</pre></div>";
                                    }
                                    $this->entries .= "
                                    <a href='#' rel='#metadata' style='font-size:12px !important; position: absolute; left:190px; top:3px;' class='tracy-toggle tracy-collapsed'>Metadata</a>
                                    <div id='metadata' class='tracy-section tracy-collapsed'>
                                        <table id='metadata-table' style='margin-bottom:15px; width:100%'>
                                            <tbody>";
                                                if(isset($item['header']['X-Mailer'])) $this->entries .= "<tr><td>X-Mailer</td><td>".$this->e($item['header']['X-Mailer'])."</td></tr>";
                                                foreach(array('priority' => 'Priority', 'default_charset' => 'Default Charset', 'dispositionNotification' => 'Disposition Notification', 'addSignature' => 'Add Signature', 'sendSingle' => 'Send Single', 'sendBulk' => 'Send Bulk', 'useSentLog' => 'Use Sent Log', 'wrapText' => 'Wrap Text', 'sender_signature' => 'Sender Signature', 'sender_signature_html' => 'Sender Signature HTML') as $param => $label) {
                                                    if(isset($item[$param])) $this->entries .= "<tr><td>".$label."</td><td>".(is_bool($item[$param]) ? ($item[$param] ? 'true' : 'false') : $this->e(is_array($item[$param]) ? json_encode($item[$param]) : $item[$param]))."</td></tr>";
                                                }
                                            $this->entries .= "
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <br />";
            }
            $this->entries .= '</div>';
        }
        else {
            $this->iconColor = TracyDebugger::COLOR_NORMAL;
            $this->entries = 'No emails sent';
        }

        $this->icon = '
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" version="1.1" x="0px" y="0px" viewBox="0 0 14 14" style="enable-background:new 0 0 14 14;" xml:space="preserve" width="16px" height="16px">
            <g>
                <path class="emailInterceptorIconPath" d="M7,9L5.268,7.484l-4.952,4.245C0.496,11.896,0.739,12,1.007,12h11.986    c0.267,0,0.509-0.104,0.688-0.271L8.732,7.484L7,9z" fill="'.$this->iconColor.'"/>
                <path class="emailInterceptorIconPath" d="M13.684,2.271C13.504,2.103,13.262,2,12.993,2H1.007C0.74,2,0.498,2.104,0.318,2.273L7,8    L13.684,2.271z" fill="'.$this->iconColor.'"/>
                <polygon class="emailInterceptorIconPath" points="0,2.878 0,11.186 4.833,7.079" fill="'.$this->iconColor.'"/>
                <polygon class="emailInterceptorIconPath" points="9.167,7.079 14,11.186 14,2.875" fill="'.$this->iconColor.'"/>
            </g>
        </svg>
        ';
        return $this->buildTab('Mail Interceptor', 'Mail Interceptor', ' ' . ($this->mailCount > 0 ? '<span class="mailCount">' . $this->mailCount . '</span>' : ''));
    }


    public function getPanel() {
        $out = $this->buildPanelHeader('Mail Interceptor', false, true);

        $out .= '
        <script' . TracyDebugger::getNonceAttr() . '>
            var tracyMailCookieToken = ' . json_encode((string) $this->wire('session')->tracyActionToken) . ';
            function clearEmails() {
                document.cookie = "tracyClearMailItems=true;expires=0;path=/";

                var elements = tracyDoc.getElementsByClassName("mail-items");
                while(elements.length > 0) {
                    elements[0].parentNode.removeChild(elements[0]);
                }

                var icons = tracyDoc.getElementsByClassName("emailInterceptorIconPath");
                i=0;
                while(i < icons.length) {
                    icons[i].style.fill="'.TracyDebugger::COLOR_NORMAL.'";
                    i++;
                }

                var mailCounts = tracyDoc.getElementsByClassName("mailCount");
                i=0;
                while(i < mailCounts.length) {
                    mailCounts[i].textContent="";
                    i++;
                }
            }

            function setTestEmail(status) {
                var setEmailButton = tracyDoc.getElementById("setEmailButton");
                var removeEmailButton = tracyDoc.getElementById("removeEmailButton");
                if(status === "remove") {
                    document.cookie = "tracyTestEmail=;expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/";
                    tracyDoc.getElementById("tracyTestEmail").value = "";
                    removeEmailButton.disabled = true;
                    setEmailButton.disabled = false;
                    tracyDoc.getElementById("tracyTestEmail").style.color = "#000000";
                }
                else if(tracyDoc.getElementById("tracyTestEmail").value != "") {
                    document.cookie = "tracyTestEmail="+tracyMailCookieToken+"|"+tracyDoc.getElementById("tracyTestEmail").value+"; expires=0; path=/";
                    removeEmailButton.disabled = false;
                    setEmailButton.disabled = true;
                    tracyDoc.getElementById("tracyTestEmail").style.color = "#009900";
                }
            }

            var el;
            el = tracyDoc.getElementById("tracyClearEmails");
            if(el) el.addEventListener("click", function() { clearEmails(); });
            el = tracyDoc.getElementById("setEmailButton");
            if(el) el.addEventListener("click", function() { setTestEmail("set"); });
            el = tracyDoc.getElementById("removeEmailButton");
            if(el) el.addEventListener("click", function() { setTestEmail("remove"); });
            document.addEventListener("click", function(e) {
                var clicked = (e.composedPath && e.composedPath()[0]) || e.target;
                var link = clicked && clicked.closest ? clicked.closest(".tracy-mail-load-remote") : null;
                if(!link) return;
                e.preventDefault();
                var frame = link.parentNode.querySelector("iframe");
                if(frame) frame.srcdoc = tracyTrusted.html(link.getAttribute("data-srcdoc"));
                link.parentNode.removeChild(link);
            });
        </script>

        ' . $this->openPanel() . '
            <fieldset id="mailInterceptor">';
                $out .= '
                <p>
                    <input type="text" style="width:250px !important; color:'.(TracyDebugger::tokenCookie('tracyTestEmail') ? '#009900' : '#000000').'" id="tracyTestEmail" name="tracyTestEmail" aria-label="Test email address" placeholder="Test Email Address" value="'.$this->e(TracyDebugger::tokenCookie('tracyTestEmail')).'">
                </p>
                <input id="setEmailButton" type="submit" value="Set Email" />&nbsp;
                <input id="removeEmailButton" type="submit" value="Remove Email" />&nbsp;
            </fieldset>
            <br /><br />
        ';
            $out .= $this->entries;
            return $this->closePanel($out, 'mailInterceptor');
    }

    protected function formatEmailAddress($addresses, $names) {
        $styledAddresses = '';
        if(!is_array($addresses)) $addresses = array($addresses);
        foreach($addresses as $address) {
            if($names) {
                $styledAddresses .= $this->e(isset($names[$address]) ? $names[$address] : '').' &lt;'.$this->e($address).'&gt;<br />';
            }
            else {
                $styledAddresses .= $this->e($address).'<br />';
            }
        }
        return $styledAddresses;
    }

    protected function formatAttachments($attachments) {
        $styledAttachments = '';
        if(!is_array($attachments)) $attachments = array($attachments);
        foreach($attachments as $key => $val) {
            $attachment = is_numeric($key) ? $val : $key;
            $styledAttachments .= '<a href="'.$this->e(str_replace($this->wire('config')->paths->root, $this->wire('config')->urls->root, $attachment)).'">'.$this->e($this->stripRootPath($attachment)) . '</a><br />';
        }
        return $styledAttachments;
    }

    /**
     * Escape for HTML: email fields can carry text from site visitors (form submissions etc)
     */
    protected function e($str) {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }

}
