// World coordinates for the miniature illustrations are 640 × 360, independent of the display.
export const TAU = 2 * Math.PI;
export const clamp = n => Math.max(0, Math.min(1, n));
export function ease(t, start = 0, end = 1) {
    const u = clamp((t - start) / (end - start));
    return u * u * (3 - 2 * u);
}

// Stable grain and stipple when the playhead is moved in either direction.
export function grain(i) {
    const noise = Math.sin(i * 71.791 + 8.2) * 9143;
    return noise - Math.floor(noise);
}

export function drawing(ctx) {
    function local(x, y, angle, draw) {
        ctx.save();
        ctx.translate(x, y);
        ctx.rotate(angle);
        draw();
        ctx.restore();
    }
    function alpha(value, draw) {
        ctx.save();
        ctx.globalAlpha = clamp(value);
        draw();
        ctx.restore();
    }
    function box(x, y, w, h, color, radius = 0) {
        ctx.fillStyle = color;
        if (!radius) return ctx.fillRect(x, y, w, h);
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, radius);
        ctx.fill();
    }
    function line(points, color, weight = 1, fill = false) {
        ctx.beginPath();
        ctx.moveTo(points[0][0], points[0][1]);
        for (let i = 1; i < points.length; i++) ctx.lineTo(points[i][0], points[i][1]);
        if (fill) {
            ctx.closePath();
            ctx.fillStyle = color;
            ctx.fill();
        } else {
            ctx.strokeStyle = color;
            ctx.lineWidth = weight;
            ctx.stroke();
        }
    }
    function disk(x, y, r, color, weight = 0, start = 0, end = TAU) {
        ctx.beginPath();
        ctx.arc(x, y, r, start, end);
        if (weight) {
            ctx.lineWidth = weight;
            ctx.strokeStyle = color;
            ctx.stroke();
        } else {
            ctx.fillStyle = color;
            ctx.fill();
        }
    }
    function label(text, x, y, size, color, face = 'Inter', align = 'left') {
        ctx.fillStyle = color;
        ctx.font = '600 ' + size + 'px "' + face + '"';
        ctx.textAlign = align;
        ctx.fillText(text, x, y);
    }
    function dots(count, color, opacity, max = 2) {
        alpha(opacity, () => {
            for (let i = 0; i < count; i++) {
                box(grain(i) * 640, grain(i + 440) * 360, 1 + grain(i + 5) * max, 1, color);
            }
        });
    }
    function grid(gap, color, opacity) {
        alpha(opacity, () => {
            for (let x = 0; x < 640; x += gap) box(x, 0, 1, 360, color);
            for (let y = 0; y < 360; y += gap) box(0, y, 640, 1, color);
        });
    }
    // Reveal a path by actual length so the tip moves at a constant speed across corners.
    function trace(points, progress, color, weight) {
        const lengths = points.slice(1).map(([x, y], i) => Math.hypot(x - points[i][0], y - points[i][1]));
        let remaining = lengths.reduce((a, b) => a + b, 0) * clamp(progress);
        const drawn = [points[0]];
        for (const [i, length] of lengths.entries()) {
            const [x, y] = points[i];
            const f = length === 0 ? 1 : clamp(remaining / length);
            drawn.push([x + f * (points[i + 1][0] - x), y + f * (points[i + 1][1] - y)]);
            remaining -= length;
            if (remaining <= 0) break;
        }
        line(drawn, color, weight);
        return drawn.at(-1);
    }

    return { ctx, local, alpha, box, line, disk, label, dots, grid, trace,
        poly: (points, color) => line(points, color, 0, true) };
}
