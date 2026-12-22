import { TAU, ease, grain } from './drawing.mjs';

function skyline(pen, { ink, accent, second, paper }, t, v) {
    const { box, disk, alpha } = pen;
    disk(438 - 123 * t, 85 + 54 * t, 49, accent);
    for (let layer = 0; layer < 3; layer++) {
        for (let i = 0; i < 23; i++) {
            const x = i * 42 - (45 + 104 * layer) * t;
            const y = 66 + 54 * layer + 88 * grain(i + v + 7 * layer);
            box(x, y, 42, 360 - y, paper);
            alpha(0.35 + layer * 0.3, () => box(x, y, 42, 360 - y, layer === 1 ? second : ink));
            for (let j = 0; j < 5; j++) {
                if (grain(i * 10 + j) > 0.28) box(x + 9, y + j * 16 + 8, 7, 8, j % 4 ? paper : accent);
                if (grain(i * 7 + j) > 0.45) box(x + 23, y + j * 16 + 8, 7, 8, paper);
            }
        }
    }
}

export function film(pen, palette, t, v, slug) {
    const { ink, paper, second } = palette;
    const { local, line, box, alpha, dots, label } = pen;
    skyline(pen, palette, t, v);
    if (slug === 'double-exposure') {
        alpha(0.24, () => {
            for (let i = 0; i < 47; i++) {
                const x = i * 19 + t * 145 - 151;
                box(x, 0, 2 + grain(i) * 24, 108 + 164 * grain(i + 4), ink);
            }
        });
    } else if (slug === 'ascii-crt') {
        for (let y = 0; y < 360; y += 6) alpha(0.23, () => box(0, y, 640, 2, ink));
        for (let i = 0; i < 84; i++) {
            label(['+', '/', '#', '0'][i % 4], grain(i) * 640, grain(i + 9) * 360, 12, paper, 'JetBrains Mono');
        }
    } else if (slug === 'backrooms') {
        local(320, 179, 0, () => {
            for (let i = 0; i <= 7; i++) {
                const size = 39 + ((i + t * 2) % 8) ** 2 * 7;
                const corners = [[-size, -size / 2], [size, -size / 2], [size, size / 2], [-size, size / 2]];
                line([...corners, corners[0]], second, Math.max(2, size / 23));
            }
        });
    } else {
        for (let i = 0; i < 10; i++) {
            const x = grain(i + 14) * 640 + 6 * Math.sin(t * 9 + i);
            alpha(0.28, () => line([[x, 0], [x + i * 0.6, 360]], paper));
        }
        for (const x of [0, 616]) {
            box(x, 0, 24, 360, ink);
            for (let j = -1; j < 14; j++) box(x + 5, j * 31 + (t * 180 % 31), 14, 16, paper, 3);
        }
    }
    dots(1100, ink, 0.19);
}

export function montage(pen, palette, t, v, slug) {
    const { disk, line, alpha, box, label, trace, local } = pen;
    const { ink, paper, accent } = palette;
    const zoom = 1 + 0.27 * ease(t, 0.1, 0.92);
    local(320, 180, 0, () => {
        pen.ctx.scale(zoom, zoom);
        pen.ctx.translate(-320, -180);
        skyline(pen, palette, t, v);
    });
    if (slug === 'countdown') {
        alpha(0.81, () => box(0, 0, 640, 360, paper));
        disk(320, 180, 121, ink, 2);
        disk(320, 180, 110, ink, 1);
        line([[0, 180], [640, 180]], ink);
        line([[320, 0], [320, 360]], ink);
        disk(320, 180, 116, accent, 6, -Math.PI / 2, (TAU * (4 * t % 1)) - Math.PI / 2);
        label(String(Math.ceil(4 - t * 4)), 320, 238, 166, ink, 'Inter', 'center');
    } else if (['telestrator', 'visual-investigation'].includes(slug)) {
        disk(422 - 90 * t, 97 + 22 * t, 65, accent, 6, -1.3, TAU * ease(t, 0, 0.66) - 1.3);
        trace([[118, 256], [191, 177], [267, 136], [242, 133], [267, 136], [255, 158]], ease(t, 0.39, 0.95), paper, 5);
    } else {
        const x = -430 * (1 - ease(t, 0.19, 0.47));
        box(x, 242, 377, 72, paper);
        box(x, 242, 16, 72, accent);
        label('DANS LA VILLE', x + 38, 290, 36, ink, v % 2 ? 'Newsreader' : 'Inter');
        box(0, 318, 600 * ease(t, 0.35, 1), 4, accent);
    }
}

export function pixels(pen, { paper, ink, accent, second }, t, v, slug) {
    const { box, disk, local, line, alpha } = pen;
    const arcade = slug === 'game-show';
    const progress = ease(t, 0.04, 0.94) * 5;
    const x = 70 + 100 * progress;
    if (!arcade) {
        for (let i = 0; i < 40; i++) {
            const y = 122 + Math.round(3 * Math.sin(i * 0.58 + v)) * 16;
            alpha(0.15, () => box(i * 16, y, 16, 360 - y, second));
        }
    }
    for (let i = 0; i < 6; i++) {
        const h = (i % 3) * 30;
        local(70 + i * 100, 271 - h, 0, () => {
            const lit = progress >= i;
            if (arcade) disk(0, 10, 44, lit ? accent : ink, 4);
            box(-34, 0, 68, 16, lit ? accent : ink);
            box(-27, 16, 54, 7, second);
            if (!lit) {
                const y = -83 + 3 * Math.sin(i + t * TAU);
                line([[-10, y], [0, y - 13], [10, y], [0, y + 13], [-10, y]], accent, 4);
            }
        });
    }
    const step = Math.floor(progress), u = progress - step;
    const y = 258 - 30 * ((step % 3) * (1 - u) + ((step + 1) % 3) * u) - 73 * u * (1 - u) * 4;
    local(Math.round(x), Math.round(y), 0, () => {
        box(-16, -26, 32, 32, ink);
        box(-12, -22, 24, 14, paper);
        for (const a of [-5, 6]) {
            box(a, -18, 4, 6, ink);
            box(a - 4, 6, 10, 6, ink);
        }
        box(-8, -36, 16, 10, second);
    });
}
