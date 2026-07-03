// === WIDGET VIDEO PLAYER INTERCEPTOR ===
(function() {
    function handleWidgetLinks() {
        document.querySelectorAll('a[href*="widget/play"]').forEach(function(link) {
            if (link.dataset.widgetified) return;
            link.dataset.widgetified = '1';
            var href = link.getAttribute('href');
            var span = document.createElement('span');
            span.innerHTML = link.innerHTML;
            span.style.cssText = 'color:#a78bfa;cursor:pointer;text-decoration:underline;font-weight:600;';
            span.title = 'Click to play in widget';
            span.addEventListener('click', function(ev) {
                ev.preventDefault();
                ev.stopPropagation();
                ev.stopImmediatePropagation();
                var url = new URL(href, window.location.origin);
                var vid = url.searchParams.get('v');
                var title = url.searchParams.get('t') || 'Video';
                if (!vid) return;
                document.querySelectorAll('.widget-panel iframe[src*="youtube.com/embed/"]').forEach(function(f) {
                    f.closest('.widget-panel').remove();
                });
                var widget = document.createElement('div');
                widget.className = 'widget-panel';
                widget.style.cssText = 'position:fixed;bottom:20px;right:20px;width:480px;height:320px;z-index:10000;background:#111;border-radius:12px;border:2px solid #a78bfa;box-shadow:0 8px 32px rgba(0,0,0,0.5);overflow:hidden;resize:both;';
                widget.innerHTML = '<div style="background:#1a1f2e;padding:8px 12px;display:flex;justify-content:space-between;align-items:center;cursor:move;"><span style="color:#a78bfa;font-weight:600;font-size:13px;">🎬 ' + title + '</span><button style="background:none;border:none;color:#fff;font-size:18px;cursor:pointer;">✕</button></div><iframe src="https://www.youtube.com/embed/' + vid + '?autoplay=1" style="width:100%;height:calc(100% - 36px);border:none;" allow="autoplay;encrypted-media;picture-in-picture" allowfullscreen></iframe>';
                document.body.appendChild(widget);
                widget.querySelector('button').addEventListener('click', function() { widget.remove(); });
                var header = widget.querySelector('div[style*="cursor:move"]');
                var isDragging = false, startX, startY, origX, origY;
                header.addEventListener('mousedown', function(e) {
                    isDragging = true; startX = e.clientX; startY = e.clientY;
                    origX = widget.offsetLeft; origY = widget.offsetTop;
                    widget.style.right = 'auto'; widget.style.bottom = 'auto';
                    widget.style.left = origX + 'px'; widget.style.top = origY + 'px';
                    e.preventDefault();
                });
                document.addEventListener('mousemove', function(e) {
                    if (!isDragging) return;
                    widget.style.left = (origX + e.clientX - startX) + 'px';
                    widget.style.top = (origY + e.clientY - startY) + 'px';
                });
                document.addEventListener('mouseup', function() { isDragging = false; });
                fetch(href, {method: 'GET'}).catch(function(){});
            });
            link.parentNode.replaceChild(span, link);
        });
    }
    handleWidgetLinks();
    var observer = new MutationObserver(function() { setTimeout(handleWidgetLinks, 100); });
    observer.observe(document.body, {childList: true, subtree: true});
})();
