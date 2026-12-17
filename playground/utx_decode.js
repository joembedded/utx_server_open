// UTX-Messdatei, Format 1.0. Siehe docs/Binaere_Messdaten.md und UtdDecode.php.
const ESC = 0xfe;
const float32 = new DataView(new ArrayBuffer(4));

// Für die Rundungsgrenze des größten endlichen Wertes zählt als Nachbar
// die nächste Zweierpotenz. Die Bits enthalten hier kein Vorzeichen.
function magnitude(bits, half) {
    if (half) {
        const exponent = bits >> 10;
        return exponent ? (1024 + (bits & 1023)) * 2 ** (exponent - 25) : bits * 2 ** -24;
    }
    if (bits === 0x7f800000) return 2 ** 128;
    float32.setUint32(0, bits);
    return float32.getFloat32(0);
}

function valueText(bits, half) {
    // Das reservierte Fehlerband vor der Float-Umwandlung auswerten.
    const errorBase = half ? 0xf800 : 0xff000000;
    const infinity = half ? 0x7c00 : 0x7f800000;
    const sign = bits & (half ? 0x8000 : 0x80000000) ? "-" : "";
    if (bits >= errorBase && bits < errorBase + (half ? 1024 : 0x800000)) {
        const code = bits - errorBase;
        return code > 0 && code <= 1023 ? "Err" + (1999 + code) : "Err?";
    }
    bits &= half ? 0x7fff : 0x7fffffff;
    if (bits > infinity) return "nan";
    if (bits === infinity) return sign + "inf";
    if (!bits) return "0";
    const value = magnitude(bits, half);
    if (value < 1e15 && Number.isInteger(value)) return sign + value;

    // Wie am Server: kürzeste Darstellung zwischen den Rundungsgrenzen.
    // Eine zusätzliche Stelle behalten, wenn der Wert damit exakt ist.
    const low = (value + magnitude(bits - 1, half)) / 2;
    const high = (value + magnitude(bits + 1, half)) / 2;
    let digits = 1;
    let rounded = Number(value.toPrecision(digits));
    while (rounded <= low || rounded >= high) {
        rounded = Number(value.toPrecision(++digits));
    }
    if (Number(value.toPrecision(digits + 1)) === value) rounded = value;
    // Der Server verwendet Festkomma bis einschließlich Exponent -7.
    if (rounded >= 1e-7 && rounded < 1e-6) {
        return sign + rounded.toFixed(7 + digits).replace(/0+$/, "");
    }
    return sign + String(rounded).replace("e+", "e");
}

function dateText(seconds) {
    if (seconds === null) return "";
    return new Date(seconds * 1000).toISOString().replace(".000Z", "Z");
}

function csvText(measurements, german) {
    const separator = german ? ";" : ",";
    const channels = new Set();
    for (const { values } of measurements) {
        for (const channel of values.keys()) channels.add(channel);
    }
    const columns = [...channels].sort((a, b) => a - b);
    const header = ["Zeit_UTC", "Unix_s", "Alarm", ...columns.map(id => "Kanal_" + id)];
    const rows = [header.join(separator)];
    for (const { time, alarm, values } of measurements) {
        const row = [dateText(time), time ?? "", Number(alarm)];
        for (const channel of columns) {
            const value = values.get(channel) ?? "";
            row.push(german ? value.replace(".", ",") : value);
        }
        rows.push(row.join(separator));
    }
    return rows.join("\r\n");
}

class FormatError extends Error {}

/**
 * Ganze UTD-Datei als ArrayBuffer, Uint8Array oder Binärstring (ein Zeichen
 * je Byte) lesen. Rückgabe: Klartext mit LF und UTX-Zeit (UTC).
 */
export function utx_decode(input) {
    return decodeUtd(input).text;
}

/** Klartext und Messdaten für den CSV-Export aus denselben Sätzen erzeugen. */
export function decodeUtd(input) {
    let bytes = input;
    if (input instanceof ArrayBuffer) bytes = new Uint8Array(input);
    if (typeof input === "string") {
        bytes = Uint8Array.from(input, c => {
            if (c.charCodeAt(0) > 255) throw new TypeError("Binärstring erwartet");
            return c.charCodeAt(0);
        });
    }
    if (!(bytes instanceof Uint8Array)) throw new TypeError("UTD-Dateibytes erwartet");

    const decoder = new TextDecoder("utf-8", { fatal: true });
    const lines = [];
    const measurements = [];
    let pos = 0;

    function addMeasurement(time, alarm, values) {
        measurements.push({ time, alarm, values });
        const fields = [dateText(time) || "-", "Alarm=" + Number(alarm)];
        for (const [channel, value] of values) fields.push(channel + ":" + value);
        lines.push(fields.join(" "));
    }

    function readByte() {
        if (pos >= bytes.length) throw new FormatError("Unvollständiger Satz am Dateiende");
        if (bytes[pos] !== ESC) return bytes[pos++];
        const code = bytes[pos + 1];
        if (code === undefined) {
            pos++;
            throw new FormatError("Unvollständiges Escape am Dateiende");
        }
        // Den neuen Anfang stehen lassen, damit die Hauptschleife ihn liest.
        if (code > 1) throw new FormatError("Satz abgebrochen");
        pos += 2;
        return ESC + code;
    }

    function readNumber(length) {
        let value = 0;
        while (length--) value = value * 256 + readByte();
        return value;
    }

    function measurement(code) {
        const type = code & ~0x10;
        if (![2, 4, 5, 6].includes(type)) throw new FormatError("Ungültiger Code 0x" + code.toString(16));
        const alarm = type === 4 || type === 6;
        const time = type <= 4 ? readNumber(4) : null;
        const values = new Map();
        function add(channel, half) {
            values.set(channel, valueText(readNumber(half ? 2 : 4), half));
        }

        let channel = 0;
        let control;
        while ((control = readByte()) < 0x80) {
            if (control === 0) {
                const next = readByte();
                if (next < channel || next >= 90) throw new FormatError("Ungültiger Kanalsprung");
                channel = next;
            } else {
                const count = control & 0x3f;
                if (!count || channel + count > 90) throw new FormatError("Ungültiger Kanalblock");
                for (let i = 0; i < count; i++) add(channel++, Boolean(control & 0x40));
            }
        }

        // Erste HK-Maske im letzten Steuerbyte, zweite optional nach den Werten.
        for (let bit = 0; bit < 7; bit++) {
            if (control & (1 << bit)) add(90 + bit, true);
        }
        if (code & 0x10) {
            const mask = readByte();
            if (mask < 0x81 || mask > 0x87) throw new FormatError("Ungültige zweite HK-Maske");
            for (let bit = 0; bit < 3; bit++) {
                if (mask & (1 << bit)) add(97 + bit, true);
            }
        }
        addMeasurement(time, alarm, values);
    }

    function readText() {
        const start = pos;
        while (pos < bytes.length && bytes[pos] !== ESC && bytes[pos] !== 10) pos++;
        const raw = bytes.subarray(start, pos);
        if (bytes[pos] === 10) pos++;
        let line;
        try {
            line = decoder.decode(raw).replace(/\r$/, "");
        } catch {
            throw new FormatError("Ungültiger UTF-8-Text");
        }
        if (/[\x00-\x08\x0b-\x1f\x7f]/.test(line)) throw new FormatError("Ungültige Textzeile");
        const match = /^!(\*?)(\d{1,10}|-)(?=\s|$)/.exec(line);
        if (!match) {
            lines.push(line.replace(/^!/, ""));
            return;
        }
        const time = match[2] === "-" ? null : Number(match[2]);
        const values = new Map();
        // Nur Kanalnummern, Messwerte und Fehlercodes in CSV-Zellen übernehmen.
        const fields = line.slice(match[0].length).trim();
        for (const field of fields ? fields.split(/\s+/) : []) {
            const pair = /^(\d{1,2}):([+-]?(?:(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?|inf|nan)|Err(?:\d+|\?))$/i.exec(field);
            if (!pair || values.has(Number(pair[1]))) {
                throw new FormatError("Ungültige Textmessung: " + line.slice(1));
            }
            values.set(Number(pair[1]), pair[2]);
        }
        addMeasurement(time, match[1] === "*", values);
    }

    while (pos < bytes.length) {
        const start = pos;
        try {
            if (bytes[pos] !== ESC) {
                readText();
                continue;
            }
            pos++;
            if (pos === bytes.length || bytes[pos] === ESC) throw new FormatError("Escape ohne Code");
            const code = bytes[pos++];
            if (code === 3) continue; // BREAK
            if (code === 7 || code === 8) {
                const result = code === 7 ? 0 : readNumber(2);
                const signed = result >= 0x8000 ? result - 0x10000 : result;
                lines.push(signed ? "<TRANSF.ERR:" + signed + ">" : "<TRANSF.OK>");
            } else {
                measurement(code);
            }
        } catch (error) {
            if (!(error instanceof FormatError)) throw error;
            lines.push("? Byte " + start + ": " + error.message);
        }
    }
    return {
        text: lines.join("\n"),
        measurementCount: measurements.length,
        csv: ({ german = false } = {}) => csvText(measurements, german)
    };
}
