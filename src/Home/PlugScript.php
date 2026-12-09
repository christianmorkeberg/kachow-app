<?php

declare(strict_types=1);

namespace App\Home;

/**
 * The script that goes on each Shelly smart plug (the plug's web page → Scripts): once a minute it reads the plug's own meter (Switch.GetStatus id 0 → apower watts, aenergy.total
 * Wh, output, voltage) and calls api/plug-hook.php with it, naming itself by its own device id — so the SAME script (and token) goes on every plug and nothing has to
 * be edited per plug. mJS (Shelly's JavaScript): no arrow functions or template strings. The token is the user's private 'shelly' token (it only lets the holder post readings).
 */
final class PlugScript
{
    public static function code(string $baseUrl, string $token): string
    {
        $hook = rtrim($baseUrl, '/') . '/api/plug-hook.php?t=' . $token;

        return <<<JS
// Kachow: reports this plug's power use to the server once a minute. Private: it contains your token — do not share or paste it anywhere public.
let HOOK = "{$hook}";
let SSL = "ca.pem";   // if the console says the TLS check failed, change this to "*" (no certificate check)
let EVERY_MS = 60000;
let ID = Shelly.getDeviceInfo().id;
let busy = false;

function report() {
  if (busy) { return; }
  busy = true;
  // Ask the plug's own RPC (the same answer as its web page's switch status) instead of the cached component, and say what came back when it has no power in it.
  Shelly.call("Switch.GetStatus", { id: 0 }, function (sw, ec, em) {
    if (ec !== 0 || !sw) { busy = false; print("kachow: could not read the meter", ec, em); return; }
    if (sw.apower === undefined) { busy = false; print("kachow: no apower in the switch status:", JSON.stringify(sw)); return; }
    let url = HOOK + "&plug=" + ID + "&w=" + sw.apower + "&on=" + (sw.output ? 1 : 0);
    if (sw.aenergy && sw.aenergy.total !== undefined) { url = url + "&wh=" + sw.aenergy.total; }
    if (sw.voltage !== undefined) { url = url + "&v=" + sw.voltage; }
    // On Shelly the HTTP calls are RPC methods (there is no global HTTP object in mJS).
    Shelly.call("HTTP.GET", { url: url, timeout: 15, ssl_ca: SSL }, function (r, ec2, em2) {
      busy = false;
      if (ec2 !== 0 || !r) { print("kachow: send failed", ec2, em2); }
      else if (r.code !== 200) { print("kachow: the server answered", r.code); }
      else { print("kachow: sent", sw.apower, "W - the server answered 200"); }
    });
  });
}

Timer.set(EVERY_MS, true, report);
Timer.set(3000, false, report);   // and once right after it starts
print("kachow: plug script running as", ID);
JS;
    }
}
