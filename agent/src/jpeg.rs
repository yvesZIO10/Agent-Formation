//! Un encodeur JPEG de base (séquentiel, tables de Huffman standard, sans sous-échantillonnage, pour un texte net) :
//! les captures du guide, sans dépendance de plus.
use crate::ecran::Image;

const ZIGZAG: [usize; 64] = [
    0, 1, 8, 16, 9, 2, 3, 10, 17, 24, 32, 25, 18, 11, 4, 5, 12, 19, 26, 33, 40, 48, 41, 34, 27, 20, 13, 6, 7, 14, 21, 28, 35,
    42, 49, 56, 57, 50, 43, 36, 29, 22, 15, 23, 30, 37, 44, 51, 58, 59, 52, 45, 38, 31, 39, 46, 53, 60, 61, 54, 47, 55, 62, 63,
];

// Les tables de l'annexe K de la norme, dans l'ordre naturel.
const LUMA: [u16; 64] = [
    16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80,
    62, 18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98,
    112, 100, 103, 99,
];
const CHROMA: [u16; 64] = [
    17, 18, 24, 47, 99, 99, 99, 99, 18, 21, 26, 66, 99, 99, 99, 99, 24, 26, 56, 99, 99, 99, 99, 99, 47, 66, 99, 99, 99, 99, 99,
    99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99, 99,
    99, 99,
];

type Huffman = ([u8; 16], &'static [u8]);
const DC_L: Huffman = ([0, 1, 5, 1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0], &[0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
const DC_C: Huffman = ([0, 3, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0], &[0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
const AC_L: Huffman = ([0, 2, 1, 3, 3, 2, 4, 3, 5, 5, 4, 4, 0, 0, 1, 0x7d], &[
    0x01, 0x02, 0x03, 0x00, 0x04, 0x11, 0x05, 0x12, 0x21, 0x31, 0x41, 0x06, 0x13, 0x51, 0x61, 0x07, 0x22, 0x71, 0x14, 0x32,
    0x81, 0x91, 0xa1, 0x08, 0x23, 0x42, 0xb1, 0xc1, 0x15, 0x52, 0xd1, 0xf0, 0x24, 0x33, 0x62, 0x72, 0x82, 0x09, 0x0a, 0x16,
    0x17, 0x18, 0x19, 0x1a, 0x25, 0x26, 0x27, 0x28, 0x29, 0x2a, 0x34, 0x35, 0x36, 0x37, 0x38, 0x39, 0x3a, 0x43, 0x44, 0x45,
    0x46, 0x47, 0x48, 0x49, 0x4a, 0x53, 0x54, 0x55, 0x56, 0x57, 0x58, 0x59, 0x5a, 0x63, 0x64, 0x65, 0x66, 0x67, 0x68, 0x69,
    0x6a, 0x73, 0x74, 0x75, 0x76, 0x77, 0x78, 0x79, 0x7a, 0x83, 0x84, 0x85, 0x86, 0x87, 0x88, 0x89, 0x8a, 0x92, 0x93, 0x94,
    0x95, 0x96, 0x97, 0x98, 0x99, 0x9a, 0xa2, 0xa3, 0xa4, 0xa5, 0xa6, 0xa7, 0xa8, 0xa9, 0xaa, 0xb2, 0xb3, 0xb4, 0xb5, 0xb6,
    0xb7, 0xb8, 0xb9, 0xba, 0xc2, 0xc3, 0xc4, 0xc5, 0xc6, 0xc7, 0xc8, 0xc9, 0xca, 0xd2, 0xd3, 0xd4, 0xd5, 0xd6, 0xd7, 0xd8,
    0xd9, 0xda, 0xe1, 0xe2, 0xe3, 0xe4, 0xe5, 0xe6, 0xe7, 0xe8, 0xe9, 0xea, 0xf1, 0xf2, 0xf3, 0xf4, 0xf5, 0xf6, 0xf7, 0xf8,
    0xf9, 0xfa,
]);
const AC_C: Huffman = ([0, 2, 1, 2, 4, 4, 3, 4, 7, 5, 4, 4, 0, 1, 2, 0x77], &[
    0x00, 0x01, 0x02, 0x03, 0x11, 0x04, 0x05, 0x21, 0x31, 0x06, 0x12, 0x41, 0x51, 0x07, 0x61, 0x71, 0x13, 0x22, 0x32, 0x81,
    0x08, 0x14, 0x42, 0x91, 0xa1, 0xb1, 0xc1, 0x09, 0x23, 0x33, 0x52, 0xf0, 0x15, 0x62, 0x72, 0xd1, 0x0a, 0x16, 0x24, 0x34,
    0xe1, 0x25, 0xf1, 0x17, 0x18, 0x19, 0x1a, 0x26, 0x27, 0x28, 0x29, 0x2a, 0x35, 0x36, 0x37, 0x38, 0x39, 0x3a, 0x43, 0x44,
    0x45, 0x46, 0x47, 0x48, 0x49, 0x4a, 0x53, 0x54, 0x55, 0x56, 0x57, 0x58, 0x59, 0x5a, 0x63, 0x64, 0x65, 0x66, 0x67, 0x68,
    0x69, 0x6a, 0x73, 0x74, 0x75, 0x76, 0x77, 0x78, 0x79, 0x7a, 0x82, 0x83, 0x84, 0x85, 0x86, 0x87, 0x88, 0x89, 0x8a, 0x92,
    0x93, 0x94, 0x95, 0x96, 0x97, 0x98, 0x99, 0x9a, 0xa2, 0xa3, 0xa4, 0xa5, 0xa6, 0xa7, 0xa8, 0xa9, 0xaa, 0xb2, 0xb3, 0xb4,
    0xb5, 0xb6, 0xb7, 0xb8, 0xb9, 0xba, 0xc2, 0xc3, 0xc4, 0xc5, 0xc6, 0xc7, 0xc8, 0xc9, 0xca, 0xd2, 0xd3, 0xd4, 0xd5, 0xd6,
    0xd7, 0xd8, 0xd9, 0xda, 0xe2, 0xe3, 0xe4, 0xe5, 0xe6, 0xe7, 0xe8, 0xe9, 0xea, 0xf2, 0xf3, 0xf4, 0xf5, 0xf6, 0xf7, 0xf8,
    0xf9, 0xfa,
]);

/// Le code et la longueur de chaque symbole (annexe C).
struct Codes([(u16, u8); 256]);

impl Codes {
    fn de((bits, symboles): Huffman) -> Self {
        let (mut t, mut code, mut k) = ([(0, 0); 256], 0u16, 0);
        for (l, &n) in bits.iter().enumerate() {
            for _ in 0..n {
                t[symboles[k] as usize] = (code, l as u8 + 1);
                (code, k) = (code + 1, k + 1);
            }
            code <<= 1;
        }
        Codes(t)
    }
}

struct Bits {
    sortie: Vec<u8>,
    tampon: u32,
    n: u32,
}

impl Bits {
    fn ecrire(&mut self, valeur: u32, taille: u32) {
        self.tampon = (self.tampon << taille) | (valeur & ((1 << taille) - 1));
        self.n += taille;
        while self.n >= 8 {
            self.n -= 8;
            let octet = (self.tampon >> self.n) as u8;
            self.sortie.push(octet);
            if octet == 0xFF {
                self.sortie.push(0); // un 0xFF des données n'est pas un marqueur
            }
        }
        self.tampon &= (1 << self.n) - 1;
    }

    /// Un négatif s'écrit v - 1 sur ses n bits.
    fn valeur(&mut self, v: i32, n: u32) {
        self.ecrire((if v < 0 { v - 1 } else { v }) as u32, n);
    }

    fn symbole(&mut self, codes: &Codes, s: usize) {
        let (code, l) = codes.0[s];
        self.ecrire(code as u32, l as u32);
    }
}

fn categorie(v: i32) -> u32 {
    32 - v.unsigned_abs().leading_zeros()
}

/// Un bloc 8×8 déjà quantifié, en zigzag.
fn bloc(bits: &mut Bits, c: &[i32; 64], precedent: &mut i32, dc: &Codes, ac: &Codes) {
    let diff = c[0] - *precedent;
    *precedent = c[0];
    let n = categorie(diff);
    bits.symbole(dc, n as usize);
    bits.valeur(diff, n);
    let mut zeros = 0;
    for &v in &c[1..] {
        if v == 0 {
            zeros += 1;
            continue;
        }
        while zeros >= 16 {
            bits.symbole(ac, 0xF0);
            zeros -= 16;
        }
        let n = categorie(v);
        bits.symbole(ac, (zeros << 4 | n) as usize);
        bits.valeur(v, n);
        zeros = 0;
    }
    if zeros > 0 {
        bits.symbole(ac, 0x00);
    }
}

/// L'image en JPEG, à sa taille, `qualite` de 1 à 100 comme l'IJG.
pub fn jpeg(image: &Image, qualite: u8) -> Vec<u8> {
    let echelle = match qualite.clamp(1, 100) as u32 {
        q if q < 50 => 5000 / q,
        q => 200 - 2 * q,
    };
    let quant = |base: &[u16; 64]| base.map(|b| ((b as u32 * echelle + 50) / 100).clamp(1, 255) as f64);
    let tables = [quant(&LUMA), quant(&CHROMA), quant(&CHROMA)];
    let (w, h) = (image.w.max(1), image.h.max(1));

    let mut s = vec![0xFF, 0xD8, 0xFF, 0xE0, 0, 16, b'J', b'F', b'I', b'F', 0, 1, 1, 0, 0, 1, 0, 1, 0, 0];
    for (id, q) in tables[..2].iter().enumerate() {
        s.extend([0xFF, 0xDB, 0, 67, id as u8]);
        s.extend(ZIGZAG.iter().map(|&i| q[i] as u8));
    }
    s.extend([0xFF, 0xC0, 0, 17, 8]);
    s.extend((h as u16).to_be_bytes());
    s.extend((w as u16).to_be_bytes());
    s.extend([3, 1, 0x11, 0, 2, 0x11, 1, 3, 0x11, 1]);
    for (classe, (bits, symboles)) in [(0x00, DC_L), (0x10, AC_L), (0x01, DC_C), (0x11, AC_C)] {
        s.extend([0xFF, 0xC4]);
        s.extend((19 + symboles.len() as u16).to_be_bytes());
        s.push(classe);
        s.extend(bits);
        s.extend(symboles);
    }
    s.extend([0xFF, 0xDA, 0, 12, 3, 1, 0x00, 2, 0x11, 3, 0x11, 0, 63, 0]);

    // cosinus[x][u] = C(u)/2 · cos((2x+1)uπ/16) : la DCT se fait ligne puis colonne.
    let mut cosinus = [[0.0; 8]; 8];
    for (x, ligne) in cosinus.iter_mut().enumerate() {
        for (u, c) in ligne.iter_mut().enumerate() {
            let cu = if u == 0 { std::f64::consts::FRAC_1_SQRT_2 } else { 1.0 };
            *c = cu / 2.0 * ((2 * x + 1) as f64 * u as f64 * std::f64::consts::PI / 16.0).cos();
        }
    }
    let codes = [(Codes::de(DC_L), Codes::de(AC_L)), (Codes::de(DC_C), Codes::de(AC_C))];
    let mut bits = Bits { sortie: Vec::new(), tampon: 0, n: 0 };
    let mut precedents = [0; 3];
    let mut f = [[0.0; 3]; 64]; // Y, Cb, Cr de chaque pixel du bloc
    for by in (0..h).step_by(8) {
        for bx in (0..w).step_by(8) {
            for (i, pixel) in f.iter_mut().enumerate() {
                // Le bord se prolonge par le dernier pixel.
                let (x, y) = ((bx + i % 8).min(w - 1), (by + i / 8).min(h - 1));
                let p = &image.rgb[(y * image.w + x) * 3..][..3];
                let (r, g, b) = (p[0] as f64, p[1] as f64, p[2] as f64);
                *pixel = [
                    0.299 * r + 0.587 * g + 0.114 * b - 128.0,
                    -0.168736 * r - 0.331264 * g + 0.5 * b,
                    0.5 * r - 0.418688 * g - 0.081312 * b,
                ];
            }
            for k in 0..3 {
                let mut t = [0.0; 64];
                for y in 0..8 {
                    for u in 0..8 {
                        t[y * 8 + u] = (0..8).map(|x| f[y * 8 + x][k] * cosinus[x][u]).sum();
                    }
                }
                let mut c = [0; 64];
                for (z, &i) in ZIGZAG.iter().enumerate() {
                    let (v, u) = (i / 8, i % 8);
                    let coef: f64 = (0..8).map(|y| t[y * 8 + u] * cosinus[y][v]).sum();
                    c[z] = ((coef / tables[k][i]).round() as i32).clamp(-1023, 1023);
                }
                let (dc, ac) = &codes[(k > 0) as usize];
                bloc(&mut bits, &c, &mut precedents[k], dc, ac);
            }
        }
    }
    let reste = (8 - bits.n) % 8;
    bits.ecrire((1 << reste) - 1, reste); // complété par des 1
    s.extend(bits.sortie);
    s.extend([0xFF, 0xD9]);
    s
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn jpeg_bien_forme_a_la_taille_de_l_image() {
        let (w, h) = (37, 21); // ni l'un ni l'autre multiple de 8
        let rgb = (0..w * h).flat_map(|i| [(i * 7) as u8, (i * 3) as u8, 255 - (i % 256) as u8]).collect();
        let j = jpeg(&Image { w, h, rgb }, 90);
        assert_eq!((&j[..2], &j[j.len() - 2..]), (&[0xFF, 0xD8][..], &[0xFF, 0xD9][..]));
        let sof = j.windows(2).position(|m| m == [0xFF, 0xC0]).unwrap();
        assert_eq!((u16::from_be_bytes([j[sof + 5], j[sof + 6]]), u16::from_be_bytes([j[sof + 7], j[sof + 8]])), (21, 37));
        let sos = j.windows(2).position(|m| m == [0xFF, 0xDA]).unwrap() + 14;
        let donnees = &j[sos..j.len() - 2];
        assert!(donnees.windows(2).all(|m| m[0] != 0xFF || m[1] == 0), "aucun marqueur dans les données");
        assert_eq!(Codes::de(DC_L).0[0], (0b00, 2), "le premier code DC de luminance");
        assert_eq!(categorie(-3), 2);
        let mut b = Bits { sortie: Vec::new(), tampon: 0, n: 0 };
        b.valeur(-3, 2);
        b.valeur(-1, 1);
        b.valeur(5, 3);
        b.ecrire(0b11, 2);
        assert_eq!(b.sortie, [0b0001_0111], "-3 s'écrit 00, -1 s'écrit 0, 5 s'écrit 101");
    }
}
