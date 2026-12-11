// The addresses a page chosen by a client may never reach: the private
// network, loopback and the cloud metadata service, in every way they can be
// written. Kept free of other imports so addresses.test.mjs runs it alone.
import net from 'node:net';

function ipToInt(ip) {
    return ip.split('.').reduce((acc, oct) => ((acc << 8) | Number(oct)) >>> 0, 0);
}

// The IPv4 address an IPv6 one carries: mapped (::ffff:a.b.c.d), compatible
// (::a.b.c.d) or NAT64 (64:ff9b::a.b.c.d), dotted or in hex. The URL parser
// writes http://[::ffff:169.254.169.254]/ as [::ffff:a9fe:a9fe].
export function embeddedIPv4(ip) {
    if (!net.isIPv6(ip)) return null;
    let text = String(ip).toLowerCase();
    const dotted = /(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(text);
    if (dotted) {
        const [a, b, c, d] = dotted.slice(1).map(Number);
        text = text.slice(0, dotted.index) + ((a << 8) | b).toString(16) + ':' + ((c << 8) | d).toString(16);
    }
    const [left, right] = text.includes('::') ? text.split('::') : [text, null];
    const head = left ? left.split(':') : [];
    const tail = right ? right.split(':') : [];
    const groups = right === null ? head : [...head, ...Array(8 - head.length - tail.length).fill('0'), ...tail];
    const g = groups.map((x) => parseInt(x || '0', 16));
    const zeroTo = (n) => g.slice(0, n).every((x) => x === 0);
    const carries = (zeroTo(5) && (g[5] === 0xffff || g[5] === 0)) || (g[0] === 0x64 && g[1] === 0xff9b && g.slice(2, 6).every((x) => x === 0));
    return carries ? `${g[6] >> 8}.${g[6] & 255}.${g[7] >> 8}.${g[7] & 255}` : null;
}

export function isMetadataIp(ip) {
    const v4 = embeddedIPv4(ip);
    if (v4) return isMetadataIp(v4);
    if (net.isIPv4(ip)) {
        const n = ipToInt(ip);
        // 169.254.0.0/16 (link-local / cloud metadata), 100.64.0.0/10 (CGNAT / metadata)
        return ((n & 0xffff0000) >>> 0) === 0xa9fe0000 || ((n & 0xffc00000) >>> 0) === 0x64400000;
    }
    const low = ip.toLowerCase();
    return /^fe[89ab]/.test(low) || low.startsWith('fd00:ec2:');
}

export function isPrivateOrLoopbackIp(ip) {
    // An IPv4 address written as IPv6 (::ffff:172.18.0.4, ::ffff:ac12:4) is judged as IPv4.
    const v4 = embeddedIPv4(ip);
    if (v4) return isPrivateOrLoopbackIp(v4);
    if (net.isIPv4(ip)) {
        const n = ipToInt(ip);
        return (
            ((n & 0xff000000) >>> 0) === 0x0a000000 // 10.0.0.0/8
            || ((n & 0xff000000) >>> 0) === 0x7f000000 // 127.0.0.0/8
            || ((n & 0xff000000) >>> 0) === 0x00000000 // 0.0.0.0/8
            || ((n & 0xfff00000) >>> 0) === 0xac100000 // 172.16.0.0/12
            || ((n & 0xffff0000) >>> 0) === 0xc0a80000 // 192.168.0.0/16
            || isMetadataIp(ip)
        );
    }
    const low = ip.toLowerCase();
    return (
        low === '::1'
        || low === '::'
        || low.startsWith('fc')
        || low.startsWith('fd')
        || isMetadataIp(ip)
    );
}
