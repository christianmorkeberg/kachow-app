<?php

declare(strict_types=1);

namespace App\Home;

/**
 * The script that goes on each Shelly smart plug (the plug's web page → Scripts): every 10 seconds it reads the plug's own meter (Shelly.GetStatus → the component with apower watts, aenergy.total
 * Wh, output, voltage) and calls api/plug-hook.php with it naming itself by its own device id — so the SAME script (and token) goes on every plug and nothing has to
 * be edited per plug. A second timer asks api/plug-cmd.php every second for a switch command from the assistant (set_plug). mJS (Shelly's JavaScript): no arrow functions or template strings. The token is the user's private 'shelly' token (it only lets the holder post readings).
 */
final class PlugScript
{
    public static function code(string $baseUrl, string $token): string
    {
        $hook = rtrim($baseUrl, '/') . '/api/plug-hook.php?t=' . $token;
        $cmd  = rtrim($baseUrl, '/') . '/api/plug-cmd.php?t=' . $token;

        return <<<JS
// Kachow: reports this plug's power use to the server once a minute. Private: it contains your token — do not share or paste it anywhere public.
let HOOK = "{$hook}";
let SSL = "ca.pem";   // if the console says the TLS check failed, change this to "*" (no certificate check)
let CMD = "{$cmd}";
let CMD_MS = 1000;   // every second: ask whether the assistant has a switch command waiting (a tiny request; nothing is stored)
let EVERY_MS = 10000;   // every 10 s: the card is live; the server keeps a row only when the power changed or a minute has passed
let ID = Shelly.getDeviceInfo().id;
let busy = false;
let cbusy = false;

function report() {
  if (busy) { return; }
  busy = true;
  // Read the plug's whole status and use whichever component carries the power meter (switch:0 on most plugs, pm1:0 on others), so it works whatever the model calls it.
  Shelly.call("Shelly.GetStatus", {}, function (st, ec, em) {
    if (ec !== 0 || !st) { busy = false; print("kachow: could not read the status", ec, em); return; }
    let m = null;
    let names = "";
    for (let k in st) {
      names = names + k + " ";
      if (m === null && st[k] && typeof st[k] === "object" && st[k].apower !== undefined) { m = st[k]; }
    }
    if (m === null) {
      busy = false;
      print("kachow: no component reports power. Components:", names);
      if (st["switch:0"]) { print("kachow: switch:0 =", JSON.stringify(st["switch:0"])); }
      return;
    }
    let sw = st["switch:0"];
    let on = (sw && sw.output !== undefined) ? (sw.output ? 1 : 0) : 1;
    let url = HOOK + "&plug=" + ID + "&w=" + m.apower + "&on=" + on;
    if (m.aenergy && m.aenergy.total !== undefined) { url = url + "&wh=" + m.aenergy.total; }
    if (m.voltage !== undefined) { url = url + "&v=" + m.voltage; }
    // On Shelly the HTTP calls are RPC methods (there is no global HTTP object in mJS).
    Shelly.call("HTTP.GET", { url: url, timeout: 15, ssl_ca: SSL }, function (r, ec2, em2) {
      busy = false;
      if (ec2 !== 0 || !r) { print("kachow: send failed", ec2, em2); }
      else if (r.code !== 200) { print("kachow: the server answered", r.code); }
      else { print("kachow: sent", m.apower, "W - the server answered 200"); }
    });
  });
}

// The assistant can switch the plug: a command waits on the server, the plug asks for it every second. {"set":1} = on, {"set":0} = off. Then report straight away so it is confirmed.
function check() {
  if (cbusy) { return; }
  cbusy = true;
  Shelly.call("HTTP.GET", { url: CMD + "&plug=" + ID, timeout: 5, ssl_ca: SSL }, function (r, ec, em) {
    cbusy = false;
    if (ec !== 0 || !r || r.code !== 200) { return; }
    let a = null;
    try { a = JSON.parse(r.body); } catch (e) { a = null; }
    if (a && (a.set === 0 || a.set === 1)) {
      Shelly.call("Switch.Set", { id: 0, on: a.set === 1 }, function (res, ec3, em3) {
        if (ec3 !== 0) { print("kachow: could not switch", ec3, em3); } else { print("kachow: switched", a.set === 1 ? "on" : "off"); }
        Timer.set(300, false, report);
      });
    }
  });
}

Timer.set(EVERY_MS, true, report);
Timer.set(CMD_MS, true, check);
Timer.set(3000, false, report);   // and once right after it starts
print("kachow: plug script running as", ID);
JS;
    }
}
