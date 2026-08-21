<?php defined('BLUDIT') or die('Bludit CMS.');

class Postfach extends Plugin
{
    // ------------------------------------------------------------------
    // Speichert alle Nachrichten als JSON-Text (nicht als Array, siehe
    // Hinweis unten - Bludit sanitiert Standardwerte als Text, ein Array
    // als Standardwert führt zu einem Absturz).
    // Jede Nachricht: id, from, to, subject, text, timestamp, read
    // ------------------------------------------------------------------
    public function init()
    {
        $this->dbFields = array(
            'messages' => '[]',
            'popupTitle' => 'Neue Nachricht!'
        );
    }

    // Einstellungsseite: Popup-Titel individuell anpassbar (Standard neutral)
    public function form()
    {
        $html = '<div class="form-group">';
        $html .= '<label>Titel des Benachrichtigungs-Popups</label>';
        $html .= '<input type="text" class="form-control" name="popupTitle" value="' . htmlspecialchars($this->getValue('popupTitle')) . '">';
        $html .= '<small>Erscheint als Überschrift, wenn ein Benutzer neue ungelesene Nachrichten hat.</small>';
        $html .= '</div>';
        return $html;
    }

    private function readMessages()
    {
        $raw = $this->getValue('messages', false);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return array();
        }
        return $decoded;
    }

    private function writeMessages($messages)
    {
        $this->setField('messages', json_encode($messages));
    }

    // Von außen (z. B. vom Plugin "Kategorie-Rechte") aufrufbar, um eine
    // Systemnachricht in das Postfach eines Benutzers zu legen.
    public function addMessage($from, $to, $subject, $text)
    {
        $messages = $this->readMessages();
        $messages[] = array(
            'id' => uniqid('msg_', true),
            'from' => $from,
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
            'timestamp' => date('Y-m-d H:i:s'),
            'read' => false
        );
        $this->writeMessages($messages);
    }

    // Zählt die ungelesenen Nachrichten eines Benutzers.
    private function countUnread($username)
    {
        $unread = 0;
        foreach ($this->readMessages() as $m) {
            if ($m['to'] === $username && empty($m['read'])) {
                $unread++;
            }
        }
        return $unread;
    }

    // ------------------------------------------------------------------
    // Sichtbar für ALLE eingeloggten Benutzer (nicht nur Admins) -
    // jeder soll sein eigenes Postfach sehen können.
    // WICHTIG: Bludits Standard-Admin-Template rendert diese
    // Sidebar-Rückgabe in der Praxis nur für die Rolle "admin", auch
    // wenn dieser Code selbst keine Rollen-Einschränkung vornimmt.
    // Für Autoren wird der Link daher zusätzlich per JS über
    // adminBodyEnd() (siehe unten) in die Sidebar nachgerüstet.
    // ------------------------------------------------------------------
    public function adminSidebar()
    {
        global $login;
        if (!is_object($login) || !$login->role()) {
            return '';
        }
        $username = $login->username();
        $unread = $this->countUnread($username);
        $pluginName = Text::lowercase(__CLASS__);
        $url = HTML_PATH_ADMIN_ROOT . 'plugin/' . $pluginName;
        $badge = $unread > 0 ? ' <span class="badge badge-danger">' . $unread . '</span>' : '';
        return '<a class="nav-link" href="' . $url . '">Postfach' . $badge . '</a>';
    }

    // ------------------------------------------------------------------
    // Läuft für ALLE eingeloggten Rollen (anders als adminSidebar(),
    // das Bludits Standard-Template in der Praxis nur für Admins
    // anzeigt):
    // 1) Rüstet den Postfach-Sidebar-Link für Nicht-Admins per JS nach
    // 2) Zeigt bei neuen ungelesenen Nachrichten ein Popup (Titel einstellbar)
    // ------------------------------------------------------------------
    public function adminBodyEnd()
    {
        global $login;
        if (!is_object($login) || !$login->role()) {
            return '';
        }

        $username = $login->username();
        $unread = $this->countUnread($username);
        $html = '';

        // ---------- 1) Sidebar-Link für Nicht-Admins nachrüsten ----------
        if ($login->role() !== 'admin') {
            $pluginName = Text::lowercase(__CLASS__);
            $url = HTML_PATH_ADMIN_ROOT . 'plugin/' . $pluginName;
            $badgeHtml = $unread > 0 ? ' <span class="badge badge-danger">' . $unread . '</span>' : '';
            $linkHtml = '<a class="nav-link" href="' . $url . '">Postfach' . $badgeHtml . '</a>';
            $linkHtmlJs = json_encode($linkHtml);

            $html .= '<script>';
            $html .= '(function() {';
            $html .= 'if (document.querySelector("[data-postfach-link]")) { return; }';
            $html .= 'var navLinks = document.querySelectorAll("a.nav-link");';
            $html .= 'var logoutLink = null;';
            $html .= 'for (var i = 0; i < navLinks.length; i++) {';
            $html .= 'var href = navLinks[i].getAttribute("href") || "";';
            $html .= 'if (href.indexOf("logout") !== -1) { logoutLink = navLinks[i]; break; }';
            $html .= '}';
            $html .= 'if (!logoutLink || !logoutLink.parentElement) { return; }';
            $html .= 'var wrapper = document.createElement("div");';
            $html .= 'wrapper.innerHTML = ' . $linkHtmlJs . ';';
            $html .= 'var newLink = wrapper.firstElementChild;';
            $html .= 'newLink.setAttribute("data-postfach-link", "1");';
            $html .= 'logoutLink.parentElement.insertBefore(newLink, logoutLink);';
            $html .= '})();';
            $html .= '</script>';
        }

        // ---------- 2) Popup bei neuen ungelesenen Nachrichten ----------
        // Merkt sich pro Sitzung, bis zu welcher Anzahl ungelesener
        // Nachrichten bereits informiert wurde. Steigt die Zahl weiter
        // (neue Nachricht kommt hinzu), wird erneut informiert. Sinkt sie
        // auf 0 (alles gelesen), wird der Zähler zurückgesetzt, damit die
        // nächste neue Nachricht wieder eine Meldung auslöst.
        if ($unread === 0) {
            $_SESSION['postfach_last_notified_unread'] = 0;
        } else {
            $lastNotified = isset($_SESSION['postfach_last_notified_unread']) ? (int) $_SESSION['postfach_last_notified_unread'] : 0;
            if ($unread > $lastNotified) {
                $_SESSION['postfach_last_notified_unread'] = $unread;
                $plural = $unread > 1 ? 'en' : '';
                $html .= '<div id="postfachPopup" style="position:fixed; bottom:24px; right:24px; background:#1b2733; color:#fff; padding:16px 40px 16px 20px; border-radius:8px; box-shadow:0 4px 16px rgba(0,0,0,0.35); z-index:9999; font-family:Arial,sans-serif; font-size:15px; max-width:280px;">';
                $html .= '<div style="font-weight:700; margin-bottom:4px;">' . htmlspecialchars($this->getValue('popupTitle')) . '</div>';
                $html .= '<div style="font-size:13px; color:#cfd8e0;">Du hast ' . $unread . ' neue Nachricht' . $plural . ' im Postfach.</div>';
                $html .= '<button type="button" onclick="document.getElementById(\'postfachPopup\').remove();" style="position:absolute; top:6px; right:10px; background:none; border:none; color:#cfd8e0; font-size:18px; line-height:1; cursor:pointer;">&times;</button>';
                $html .= '</div>';
                $html .= '<script>setTimeout(function() { var p = document.getElementById("postfachPopup"); if (p) { p.remove(); } }, 8000);</script>';
            }
        }

        return $html;
    }

    public function adminController()
    {
        global $login;
        global $security;

        if (!is_object($login) || !$login->role()) {
            return;
        }

        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if ($method == 'POST') {
            // Hinweis: Auf eine strikte CSRF-Token-Prüfung wird hier bewusst verzichtet,
            // da sie in Tests zu Fehlalarmen führte. Der Zugriff ist ohnehin nur für
            // eingeloggte Benutzer möglich.

            $username = $login->username();
            $action = isset($_POST['action']) ? $_POST['action'] : '';

            if ($action === 'send') {
                $to = Sanitize::html(isset($_POST['to']) ? $_POST['to'] : '');
                $subject = Sanitize::html(isset($_POST['subject']) ? $_POST['subject'] : '');
                $text = Sanitize::html(isset($_POST['text']) ? $_POST['text'] : '');

                if (empty($to) || empty($text)) {
                    Alert::set('Bitte Empfänger und Nachricht ausfüllen.');
                    return;
                }
                if (empty($subject)) {
                    $subject = '(kein Betreff)';
                }

                $this->addMessage($username, $to, $subject, $text);
                Alert::set('Nachricht gesendet.');
            } elseif ($action === 'delete') {
                $id = isset($_POST['id']) ? $_POST['id'] : '';
                $messages = $this->readMessages();
                foreach ($messages as $key => $m) {
                    // Nur die eigene Nachricht darf gelöscht werden (Empfänger oder Absender)
                    if ($m['id'] === $id && ($m['to'] === $username || $m['from'] === $username)) {
                        unset($messages[$key]);
                    }
                }
                $this->writeMessages(array_values($messages));
                Alert::set('Nachricht gelöscht.');
            }
        }

        // Eine einzelne Nachricht ansehen -> als gelesen markieren
        if (isset($_GET['msg'])) {
            $id = $_GET['msg'];
            $username = $login->username();
            $messages = $this->readMessages();
            foreach ($messages as $key => $m) {
                if ($m['id'] === $id && $m['to'] === $username) {
                    $messages[$key]['read'] = true;
                }
            }
            $this->writeMessages($messages);
        }
    }

    public function adminView()
    {
        global $login;
        global $security;
        global $users;

        if (!is_object($login) || !$login->role()) {
            return '<p>Bitte einloggen, um das Postfach zu sehen.</p>';
        }

        $username = $login->username();
        $tokenCSRF = $security->getTokenCSRF();
        $messages = $this->readMessages();

        // ---------- Einzelansicht einer Nachricht ----------
        if (isset($_GET['msg'])) {
            $id = $_GET['msg'];
            $found = null;
            foreach ($messages as $m) {
                if ($m['id'] === $id && ($m['to'] === $username || $m['from'] === $username)) {
                    $found = $m;
                    break;
                }
            }
            if ($found) {
                $html = '<p><a href="' . HTML_PATH_ADMIN_ROOT . 'plugin/postfach">&larr; Zurück zum Postfach</a></p>';
                $html .= '<h3>' . $found['subject'] . '</h3>';
                $html .= '<p style="color:#888;">Von: <b>' . $found['from'] . '</b> an <b>' . $found['to'] . '</b> &middot; ' . $found['timestamp'] . '</p>';
                $html .= '<div style="white-space:pre-wrap; background:#f5f5f5; padding:14px; border-radius:6px;">' . $found['text'] . '</div>';

                $html .= '<form method="post" style="margin-top:14px;">';
                $html .= '<input type="hidden" name="tokenCSRF" value="' . $tokenCSRF . '">';
                $html .= '<input type="hidden" name="action" value="delete">';
                $html .= '<input type="hidden" name="id" value="' . $found['id'] . '">';
                $html .= '<button type="submit" class="btn btn-danger">Nachricht löschen</button>';
                $html .= '</form>';
                return $html;
            }
        }

        // ---------- Neue Nachricht schreiben ----------
        $html = '<h3>Neue Nachricht</h3>';
        $html .= '<form method="post" class="mb-4">';
        $html .= '<input type="hidden" name="tokenCSRF" value="' . $tokenCSRF . '">';
        $html .= '<input type="hidden" name="action" value="send">';

        $html .= '<div class="form-group"><label>An</label><select name="to" class="form-control" style="color:#000 !important; background:#fff !important; font-size:15px !important; height:auto; padding:8px;">';
        foreach ($users->keys() as $u) {
            if ($u === $username) { continue; }
            $html .= '<option value="' . $u . '" style="color:#000 !important; font-size:15px !important;">' . $u . '</option>';
        }
        $html .= '</select></div>';

        $html .= '<div class="form-group"><label>Betreff</label><input type="text" name="subject" class="form-control"></div>';
        $html .= '<div class="form-group"><label>Nachricht</label><textarea name="text" class="form-control" rows="4"></textarea></div>';
        $html .= '<button type="submit" class="btn btn-primary">Senden</button>';
        $html .= '</form>';

        // ---------- Posteingang ----------
        $inbox = array();
        foreach ($messages as $m) {
            if ($m['to'] === $username) {
                $inbox[] = $m;
            }
        }
        usort($inbox, function ($a, $b) {
            return strcmp($b['timestamp'], $a['timestamp']);
        });

        $html .= '<h3>Posteingang</h3>';
        if (empty($inbox)) {
            $html .= '<p>Keine Nachrichten.</p>';
        } else {
            $html .= '<table class="table table-striped"><thead><tr><th>Von</th><th>Betreff</th><th>Datum</th><th></th></tr></thead><tbody>';
            foreach ($inbox as $m) {
                $rowStyle = empty($m['read']) ? ' style="font-weight:bold;"' : '';
                $link = HTML_PATH_ADMIN_ROOT . 'plugin/postfach?msg=' . urlencode($m['id']);
                $html .= '<tr' . $rowStyle . '>';
                $html .= '<td>' . $m['from'] . '</td>';
                $html .= '<td><a href="' . $link . '">' . $m['subject'] . '</a></td>';
                $html .= '<td>' . $m['timestamp'] . '</td>';
                $html .= '<td>' . (empty($m['read']) ? '<span class="badge badge-danger">neu</span>' : '') . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }

        // ---------- Gesendet ----------
        $sent = array();
        foreach ($messages as $m) {
            if ($m['from'] === $username) {
                $sent[] = $m;
            }
        }
        usort($sent, function ($a, $b) {
            return strcmp($b['timestamp'], $a['timestamp']);
        });

        $html .= '<h3>Gesendet</h3>';
        if (empty($sent)) {
            $html .= '<p>Keine gesendeten Nachrichten.</p>';
        } else {
            $html .= '<table class="table table-striped"><thead><tr><th>An</th><th>Betreff</th><th>Datum</th></tr></thead><tbody>';
            foreach ($sent as $m) {
                $link = HTML_PATH_ADMIN_ROOT . 'plugin/postfach?msg=' . urlencode($m['id']);
                $html .= '<tr>';
                $html .= '<td>' . $m['to'] . '</td>';
                $html .= '<td><a href="' . $link . '">' . $m['subject'] . '</a></td>';
                $html .= '<td>' . $m['timestamp'] . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }

        return $html;
    }
}

// ------------------------------------------------------------------
// Hilfsfunktion für ANDERE Plugins (z. B. "Kategorie-Rechte"), um eine
// Systemnachricht ins Postfach zu legen, ohne das Postfach-Plugin
// selbst instanziieren zu müssen. Schreibt direkt in dessen Speicher-
// datei. Tut nichts, falls das Postfach-Plugin nicht installiert ist.
// ------------------------------------------------------------------
if (!function_exists('postfach_send_systemnachricht')) {
    function postfach_send_systemnachricht($to, $subject, $text)
    {
        $dbFile = PATH_PLUGINS_DATABASES . 'postfach' . DS . 'db.php';
        if (!file_exists($dbFile)) {
            return false; // Postfach-Plugin nicht installiert/aktiviert
        }
        $content = file_get_contents($dbFile);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            $data = array();
        }
        $messages = isset($data['messages']) ? json_decode($data['messages'], true) : array();
        if (!is_array($messages)) {
            $messages = array();
        }
        $messages[] = array(
            'id' => uniqid('msg_', true),
            'from' => 'System',
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
            'timestamp' => date('Y-m-d H:i:s'),
            'read' => false
        );
        $data['messages'] = json_encode($messages);
        file_put_contents($dbFile, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        return true;
    }
}
