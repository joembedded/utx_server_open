// node --experimental-default-type=module playground/utx_decode.test.js
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { decodeUtd, utx_decode } from "./utx_decode.js";

const read = path => readFileSync(new URL(path, import.meta.url));
const hexBytes = hex => Buffer.from(hex.replace(/\s/g, ""), "hex");
const { vectors } = JSON.parse(read("../docs/utd-vectors.json"));
for (const { name, hex, lines } of vectors) {
    const bytes = hexBytes(hex);
    const text = utx_decode(bytes);
    assert.equal(utx_decode(bytes.toString("latin1")), text, name);
    const expected = lines.map(([kind, line]) => kind === "?" ? "?" : line
        .replace(/^!\*(\d+|-)/, "$1 Alarm=1")
        .replace(/^!(\d+|-)/, "$1 Alarm=0")
        .replace(/^!U/, "U")
        .replace("1704067200", "2024-01-01T00:00:00Z")
        .replace("1711210240", "2024-03-23T16:10:40Z"));
    assert.deepEqual(text.split("\n").map(line => line.startsWith("?") ? "?" : line), expected, name);
}

// Nach Formatfehlern am nächsten Startpaar wieder aufsetzen, ohne Teilsätze.
for (const hex of ["FE 05 40", "FE 05 00 5A", "FE 05 00 03 00 02", "FE 05 00 59 42",
    "FE 15 80 80", "FE 05 41 4D", "FE 00", "FE 13", "FE"]) {
    assert.match(utx_decode(hexBytes(hex + " FE 07")), /^\? Byte 0: [^\n]+\n<TRANSF\.OK>$/, hex);
}
assert.match(utx_decode(hexBytes("FE 02 00 FE")), /^\? Byte 0: .*Dateiende$/);
assert.equal(utx_decode(hexBytes("FE 02 00 00 00 00 80")), "1970-01-01T00:00:00Z Alarm=0");
assert.equal(utx_decode(hexBytes("FE 02 FE 01 FE 01 FE 01 FE 01 80")), "2106-02-07T06:28:15Z Alarm=0");
assert.equal(utx_decode("!1797535933 0:1\r\n!*1797535993 0:2"), "2026-12-17T19:32:13Z Alarm=0 0:1\n2026-12-17T19:33:13Z Alarm=1 0:2");
assert.equal(utx_decode(""), "");

const mixed = decodeUtd(Buffer.concat([
    Buffer.from("<RESET>\n!0 90:Err2143 2:-1.25\n!*- 2:0\n"),
    hexBytes("FE 07 FE 06 41 BD 00 81 69 DC")
]));
assert.equal(mixed.measurementCount, 3);
assert.equal(mixed.csv(), [
    "Zeit_UTC,Unix_s,Alarm,Kanal_0,Kanal_2,Kanal_90",
    "1970-01-01T00:00:00Z,0,0,,-1.25,Err2143",
    ",,1,,0,",
    ",,1,-1.25,,3000"
].join("\r\n"));
assert.ok(mixed.csv({ german: true }).includes("1970-01-01T00:00:00Z;0;0;;-1,25;Err2143"));
assert.equal(decodeUtd("!1 0:=1+2\n!2 0:1 0:2\n").measurementCount, 0);

const sample = read("./testdata/data_test001.utd");
const decoded = decodeUtd(sample.buffer.slice(sample.byteOffset, sample.byteOffset + sample.byteLength));
const { text } = decoded;
const csv = decoded.csv().split("\r\n");
assert.equal(decoded.measurementCount, 388);
assert.equal(csv.length, 389);
assert.ok(csv.every(row => row.split(",").length === 11));
assert.ok(csv.includes("2026-12-17T16:58:13Z,1797526693,1,0.043435097,0.08043085,0.04369414,0.072500125,,,,"));
const lines = text.split("\n");
assert.equal(lines.length, 584);
assert.doesNotMatch(text, /^[!?*]/m);
assert.ok(lines[2].startsWith("U Time 0:°C"));
assert.equal(lines[9], "2026-12-17T16:42:07Z Alarm=1 0:0 1:0 2:0.06 3:0.03");
assert.equal(lines[274], "2026-12-17T19:32:13Z Alarm=1 0:-0.0011556149 1:-0.047037885 2:0.06474733 3:0.03821525");
assert.equal(lines[275], "2026-12-17T19:33:13Z Alarm=1 0:-0.0071772337 1:-0.015224531 2:0.02948606 3:0.044590265 90:6492 91:20.58 92:45.72 93:11.39");
console.log(`${vectors.length} Referenzvektoren, Fehlerfälle und BLE-Testdatei erfolgreich geprüft.`);
