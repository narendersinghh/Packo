// Inside the frame: tells the website how tall the form is, so there is no second scroll bar.
(function () {
  var main = document.querySelector('[data-packo-form]')
  if (!main || parent === window) return
  var tell = function () { parent.postMessage({ packoForm: main.dataset.packoForm, height: main.getBoundingClientRect().height + 4 }, '*') }
  new ResizeObserver(tell).observe(main)
  tell()
})()
