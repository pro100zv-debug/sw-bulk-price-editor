"""Browser test of the admin page JS with a fake AJAX backend.

Run: php tests/ui-render.php > /tmp/swbpe.html && python3 tests/ui-test.py /tmp/swbpe.html
"""
import sys
from playwright.sync_api import sync_playwright

FAKE = r"""
window.__installFake = function () {
  window.__calls = [];
  var state = null;
  jQuery.post = function (url, data) {
    var d = jQuery.Deferred();
    var params = typeof data === 'string'
      ? Object.fromEntries(new URLSearchParams(data))
      : data;
    window.__calls.push({ action: params.action, data: data });
    var res;
    switch (params.action) {
      case 'swbpe_preview':
        res = { success: true, data: { html: '<div id="pv">Found: 60</div>', count: 60 } };
        break;
      case 'swbpe_start':
        state = { run_id: 9, status: 'running', total: 60, processed: 0, updated: 0, skipped: 0, restored: 0, conflicts: 0 };
        res = { success: true, data: Object.assign({}, state) };
        break;
      case 'swbpe_batch':
        state = state || { run_id: 6, status: 'running', total: 60, processed: 10, updated: 9, skipped: 1, restored: 0, conflicts: 0 };
        state.processed = Math.min(60, state.processed + 25);
        state.updated = state.processed - 1;
        state.skipped = 1;
        if (state.processed >= 60) state.status = 'done';
        res = { success: true, data: Object.assign({}, state) };
        break;
      case 'swbpe_undo':
        state = state || { run_id: 7, status: 'done', total: 4, processed: 4, updated: 4, skipped: 0, restored: 0, conflicts: 0 };
        state.restored = 3; state.conflicts = 1; state.status = 'undone';
        res = { success: true, data: Object.assign({}, state) };
        break;
      case 'swbpe_history':
        res = { success: true, data: { html: '<p id="hist-new">refreshed</p>' } };
        break;
    }
    setTimeout(function () { d.resolve(res); }, 20);
    return d.promise();
  };
};
"""

fails = 0


def check(name, got, want):
    global fails
    if got == want:
        print("  ok  ", name)
    else:
        fails += 1
        print("  FAIL", name, "\n       got: ", repr(got), "\n       want:", repr(want))


with sync_playwright() as p:
    browser = p.chromium.launch(executable_path="/usr/bin/google-chrome", args=["--allow-file-access-from-files"])
    page = browser.new_page()
    errors = []
    page.on("pageerror", lambda e: errors.append(str(e)))
    page.add_init_script(FAKE)
    page.on("dialog", lambda d: d.accept())
    page.goto("file://" + sys.argv[1])

    check("no JS errors on load", errors, [])
    check("apply disabled at start", page.is_disabled("#swbpe-apply"), True)
    check("sale-only ops hidden for regular", page.eval_on_selector("#swbpe-op option[value=clear_sale]", "o => o.disabled"), True)

    page.select_option("#swbpe-target", "sale")
    check("sale-only ops shown for sale", page.eval_on_selector("#swbpe-op option[value=clear_sale]", "o => o.disabled"), False)
    page.select_option("#swbpe-op", "clear_sale")
    check("value hidden for clear sale", page.is_visible("#swbpe-value"), False)
    page.select_option("#swbpe-target", "regular")
    check("op reset to set when back to regular", page.input_value("#swbpe-op"), "set")
    check("value visible again", page.is_visible("#swbpe-value"), True)

    page.select_option("#swbpe-op", "inc_pct")
    check("% unit shown", page.inner_text("#swbpe-unit"), "%")

    page.click("#swbpe-preview")
    check("value required message", page.inner_text("#swbpe-msg"), "Enter a value.")

    page.fill("#swbpe-value", "10")
    page.select_option("#swbpe-pa_color", ["negro", "blanco"])
    page.click("#swbpe-preview")
    page.wait_for_selector("#pv")
    check("apply enabled after preview", page.is_disabled("#swbpe-apply"), False)
    sent = page.evaluate("window.__calls.filter(c => c.action === 'swbpe_preview').pop().data")
    check("preview sends attributes", "f%5Battr%5D%5Bpa_color%5D%5B%5D=negro" in sent and "blanco" in sent, True)
    check("preview sends rule", "r%5Bop%5D=inc_pct" in sent and "r%5Bvalue%5D=10" in sent, True)

    page.fill("#swbpe-value", "12")
    check("changing form disables apply", page.is_disabled("#swbpe-apply"), True)
    check("asks to preview again", page.inner_text("#swbpe-msg"), "Filters changed. Click Preview again.")

    page.click("#swbpe-preview")
    page.wait_for_function("!document.querySelector('#swbpe-apply').disabled")
    page.click("#swbpe-apply")
    page.wait_for_selector("#hist-new")
    actions = page.evaluate("window.__calls.map(c => c.action)")
    check("start + 3 batches + history", actions[-5:], ["swbpe_start", "swbpe_batch", "swbpe_batch", "swbpe_batch", "swbpe_history"])
    check("done message", page.inner_text("#swbpe-progress p"), "Done. Changed: 59, skipped: 1.")
    check("progress bar full", page.eval_on_selector(".swbpe-bar span", "s => s.style.width"), "100%")
    check("apply disabled after run", page.is_disabled("#swbpe-apply"), True)

    # Undo from a fresh page (history rendered by PHP).
    page.goto("file://" + sys.argv[1])
    page.click(".swbpe-undo")
    page.wait_for_selector("#hist-new")
    check("undo message", page.inner_text("#swbpe-progress p"), "Done. Restored: 3, left as is: 1.")
    undo_call = page.evaluate("window.__calls.filter(c => c.action === 'swbpe_undo')[0].data")
    check("undo sends run id", undo_call["run"], 7)

    page.goto("file://" + sys.argv[1])
    page.click(".swbpe-continue")
    page.wait_for_selector("#hist-new")
    check("continue runs batches for run 6", page.evaluate("window.__calls[0].data.run"), 6)

    page.set_viewport_size({"width": 1280, "height": 1400})
    page.goto("file://" + sys.argv[1])
    page.screenshot(path="/tmp/swbpe-page.png", full_page=True)
    check("no JS errors overall", errors, [])
    browser.close()

print("\n" + (f"{fails} FAILED" if fails else "All UI checks passed"))
sys.exit(1 if fails else 0)
