// Puts a Packo enquiry form where this script stands: <script src="https://.../form.js" data-form="..." async></script>
(function () {
  var script = document.currentScript
  if (!script || !script.dataset.form) return
  var home = new URL(script.src).origin
  var frame = document.createElement('iframe')
  frame.src = home + '/f/' + encodeURIComponent(script.dataset.form) + '?embed=1&page=' + encodeURIComponent(location.href.slice(0, 1000)) + '&from=' + encodeURIComponent(document.referrer.slice(0, 300))
  frame.title = script.dataset.title || 'Enquiry form'
  frame.loading = 'lazy'
  frame.style.cssText = 'display:block;width:100%;height:640px;border:0;color-scheme:light'
  addEventListener('message', function (e) {
    if (e.origin === home && e.source === frame.contentWindow && e.data && e.data.packoForm === script.dataset.form && e.data.height > 0) frame.style.height = Math.min(4000, Math.ceil(e.data.height)) + 'px'
  })
  script.parentNode.insertBefore(frame, script)
})()
