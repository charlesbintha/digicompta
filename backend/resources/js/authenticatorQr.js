// The enrollment URI fits in QR Model 2, version 5-L (one Reed–Solomon block).
const SIZE = 37;
const DATA_WORDS = 108;
const PARITY_WORDS = 26;

function multiply(a, b) {
    let value = 0;
    while (b) {
        if (b & 1) value ^= a;
        a = (a << 1) ^ (a & 0x80 ? 0x11d : 0);
        b >>>= 1;
    }
    return value;
}

function parity(data) {
    let polynomial = [1];
    let root = 1;
    for (let i = 0; i < PARITY_WORDS; i++) {
        const next = [...polynomial, 0];
        polynomial.forEach((coefficient, index) => {
            next[index + 1] ^= multiply(coefficient, root);
        });
        polynomial = next;
        root = multiply(root, 2);
    }
    const remainder = [...data, ...Array(PARITY_WORDS).fill(0)];
    for (let i = 0; i < data.length; i++) {
        const factor = remainder[i];
        polynomial.forEach((coefficient, index) => {
            remainder[i + index] ^= multiply(coefficient, factor);
        });
    }
    return remainder.slice(data.length);
}

function codewords(bytes) {
    const binary = (value, length) => value.toString(2).padStart(length, "0");
    const payload =
        "0100" +
        binary(bytes.length, 8) +
        Array.from(bytes, (byte) => binary(byte, 8)).join("") +
        "0000";
    const padded = payload.padEnd(Math.ceil(payload.length / 8) * 8, "0");
    const data = padded.match(/.{8}/g).map((word) => parseInt(word, 2));
    for (let pad = 0; data.length < DATA_WORDS; pad++) {
        data.push(pad % 2 === 0 ? 0xec : 0x11);
    }
    return [...data, ...parity(data)].map((word) => binary(word, 8)).join("");
}

export function authenticatorQr(secret) {
    if (!/^[A-Z2-7]{32}$/.test(secret)) return null;

    const uri = `otpauth://totp/DigiCSN:Compte?secret=${secret}&issuer=DigiCSN`;
    const bits = codewords(new TextEncoder().encode(uri));
    const grid = Array.from({ length: SIZE }, () => Array(SIZE).fill(null));
    const set = (x, y, dark) => {
        if (x >= 0 && y >= 0 && x < SIZE && y < SIZE) grid[y][x] = dark;
    };

    for (let i = 0; i < SIZE; i++) {
        set(6, i, i % 2 === 0);
        set(i, 6, i % 2 === 0);
    }
    for (const [cx, cy] of [
        [3, 3],
        [SIZE - 4, 3],
        [3, SIZE - 4],
    ]) {
        for (let dy = -4; dy <= 4; dy++) {
            for (let dx = -4; dx <= 4; dx++) {
                const distance = Math.max(Math.abs(dx), Math.abs(dy));
                set(cx + dx, cy + dy, distance !== 2 && distance !== 4);
            }
        }
    }
    for (let dy = -2; dy <= 2; dy++) {
        for (let dx = -2; dx <= 2; dx++) {
            set(30 + dx, 30 + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
        }
    }

    // BCH-protected format word for error correction L and mask 0.
    const format = 0x77c4;
    const formatBit = (i) => Boolean((format >> i) & 1);
    for (let i = 0; i < 6; i++) set(8, i, formatBit(i));
    set(8, 7, formatBit(6));
    set(8, 8, formatBit(7));
    set(7, 8, formatBit(8));
    for (let i = 9; i < 15; i++) set(14 - i, 8, formatBit(i));
    for (let i = 0; i < 8; i++) set(SIZE - 1 - i, 8, formatBit(i));
    for (let i = 8; i < 15; i++) set(8, SIZE - 15 + i, formatBit(i));
    set(8, SIZE - 8, true);

    let bit = 0;
    let upwards = true;
    for (let right = SIZE - 1; right >= 1; right -= 2) {
        if (right === 6) right--;
        for (let row = 0; row < SIZE; row++) {
            const y = upwards ? SIZE - 1 - row : row;
            for (let x = right; x >= right - 1; x--) {
                if (grid[y][x] !== null) continue;
                const unmasked = bits[bit++] === "1";
                set(x, y, unmasked !== ((x + y) % 2 === 0));
            }
        }
        upwards = !upwards;
    }

    const quietZone = 4;
    const path = grid
        .flatMap((row, y) =>
            row.flatMap((dark, x) =>
                dark ? [`M${x + quietZone} ${y + quietZone}h1v1h-1z`] : [],
            ),
        )
        .join("");
    return { size: SIZE + 2 * quietZone, path };
}
