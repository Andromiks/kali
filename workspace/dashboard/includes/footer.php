        </div><!-- /page-content -->
    </div><!-- /container -->

    <script>
    // Presence bar auto-refresh (every 30s, pauses when tab hidden)
    (function() {
        let presenceTimer = null;

        function updatePresence() {
            fetch('api/kali_presence.php?t=' + Date.now())
                .then(r => r.json())
                .then(d => {
                    const el = id => document.getElementById(id);
                    if (el('kaliPulse')) el('kaliPulse').textContent = d.pulse;
                    if (el('kaliStatus')) {
                        el('kaliStatus').textContent = 'Kali is ' + d.status;
                        el('kaliStatus').style.color = d.color;
                    }
                    if (el('kaliLast')) el('kaliLast').textContent = 'Last: ' + d.last_activity;
                    if (el('kaliHealth')) {
                        el('kaliHealth').textContent = d.health + '%';
                        el('kaliHealth').style.color = d.color;
                    }
                    if (el('kaliMemories')) el('kaliMemories').textContent = (d.messages_count || 0).toLocaleString();
                    if (el('kaliMood')) el('kaliMood').textContent = d.mood;
                    if (el('modelName') && d.model) el('modelName').textContent = d.model;

                    const bar = el('kali-presence');
                    if (bar) bar.style.borderColor = d.color;
                })
                .catch(() => {});
        }

        function startPolling() {
            if (!presenceTimer) presenceTimer = setInterval(updatePresence, 30000);
        }

        function stopPolling() {
            if (presenceTimer) { clearInterval(presenceTimer); presenceTimer = null; }
        }

        document.addEventListener('visibilitychange', () => {
            document.hidden ? stopPolling() : startPolling();
        });

        startPolling();
    })();
    </script>
</body>
</html>
