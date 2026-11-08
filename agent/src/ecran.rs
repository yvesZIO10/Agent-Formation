//! Comparaison d'écrans et attente de stabilité, portées de `spike/etape-0/lot0.py`.
use std::time::{Duration, Instant};

use crate::gestes::{Arret, R, banc};

const HAUT_TITRE: usize = 60;
const LARGE_DEFILEMENT: usize = 40;
const TUILE: usize = 40;
const SEUIL_PIXEL: i16 = 30;
const SEUIL_STABLE: f64 = 0.01;
const DELAI_STABLE: f64 = 6.0;
pub const SEUIL_ECART: f64 = 0.06; // celui du lot 0 : au-dessus, l'écran a vraiment changé

#[derive(Clone)]
pub struct Image {
    pub w: usize,
    pub h: usize,
    pub rgb: Vec<u8>,
}

impl Image {
    fn gris(&self, x: usize, y: usize) -> i16 {
        let p = &self.rgb[(y * self.w + x) * 3..];
        // La formule de Pillow pour convert("L").
        ((19595 * p[0] as u32 + 38470 * p[1] as u32 + 7471 * p[2] as u32 + 0x8000) >> 16) as i16
    }

    /// Une zone de l'image, bornée à ses limites.
    pub fn zone(&self, (x0, y0, x1, y1): (usize, usize, usize, usize)) -> Image {
        let (x1, y1) = (x1.clamp(1, self.w), y1.clamp(1, self.h));
        let (x0, y0) = (x0.min(x1 - 1), y0.min(y1 - 1));
        let rgb = (y0..y1).flat_map(|y| &self.rgb[(y * self.w + x0) * 3..(y * self.w + x1) * 3]).copied().collect();
        Image { w: x1 - x0, h: y1 - y0, rgb }
    }

    /// Une croix rouge sur le point visé, pour la garde qui juge un clic.
    pub fn viseur(&self, (x, y): (usize, usize)) -> Image {
        let mut image = self.clone();
        for d in 0..=40usize {
            for e in 0..3usize {
                let points = [(x + d, y + e), (x.wrapping_sub(d), y + e), (x + e, y + d), (x + e, y.wrapping_sub(d))];
                for (px, py) in points {
                    if px < image.w && py < image.h {
                        let i = (py * image.w + px) * 3;
                        image.rgb[i..i + 3].copy_from_slice(&[255, 0, 0]);
                    }
                }
            }
        }
        image
    }

    /// L'aperçu d'un écran : réduit d'un facteur entier, par moyenne de blocs, jusqu'à tenir dans `largeur`.
    pub fn reduire(&self, largeur: usize) -> Image {
        let f = self.w.div_ceil(largeur.max(1)).max(1);
        if f == 1 {
            return self.clone();
        }
        let (w, h) = (self.w / f, self.h / f);
        let mut rgb = Vec::with_capacity(w * h * 3);
        for y in 0..h {
            for x in 0..w {
                for c in 0..3 {
                    let somme: usize = (0..f)
                        .flat_map(|dy| (0..f).map(move |dx| (dx, dy)))
                        .map(|(dx, dy)| self.rgb[((y * f + dy) * self.w + x * f + dx) * 3 + c] as usize)
                        .sum();
                    rgb.push((somme / (f * f)) as u8);
                }
            }
        }
        Image { w, h, rgb }
    }

    pub fn png(&self) -> R<Vec<u8>> {
        let mut sortie = Vec::new();
        let mut e = png::Encoder::new(&mut sortie, self.w as u32, self.h as u32);
        e.set_color(png::ColorType::Rgb);
        e.set_depth(png::BitDepth::Eight);
        e.write_header().and_then(|mut w| w.write_image_data(&self.rgb)).map_err(banc)?;
        Ok(sortie)
    }
}

/// Compare par tuiles : un petit libellé changé compte autant qu'un grand aplat.
/// La barre de titre et la barre de défilement sont ignorées, comme au lot 0.
pub fn ecart(a: &Image, b: &Image) -> (f64, (usize, usize)) {
    if (a.w, a.h) != (b.w, b.h) {
        return (1.0, (0, 0));
    }
    let lignes = a.h.saturating_sub(HAUT_TITRE) / TUILE;
    let colonnes = a.w.saturating_sub(LARGE_DEFILEMENT) / TUILE;
    let mut tuiles = vec![0u32; lignes * colonnes];
    for y in 0..lignes * TUILE {
        for x in 0..colonnes * TUILE {
            if (a.gris(x, y + HAUT_TITRE) - b.gris(x, y + HAUT_TITRE)).abs() > SEUIL_PIXEL {
                tuiles[y / TUILE * colonnes + x / TUILE] += 1;
            }
        }
    }
    let mut pire = (0, 0);
    for (i, &n) in tuiles.iter().enumerate() {
        if n > pire.1 {
            pire = (i, n);
        }
    }
    let position = (pire.0 % colonnes.max(1) * TUILE, pire.0 / colonnes.max(1) * TUILE + HAUT_TITRE);
    (pire.1 as f64 / (TUILE * TUILE) as f64, position)
}

/// Attend que l'écran ne bouge plus : le temps d'attente n'est plus fixé à la main.
pub fn ecran_stable(capture: &mut impl FnMut() -> R<Image>, arret: &Arret) -> R<Image> {
    let fin = Instant::now() + Duration::from_secs_f64(DELAI_STABLE);
    let mut avant = capture()?;
    while Instant::now() < fin {
        arret.pause(0.25)?;
        let apres = capture()?;
        if ecart(&avant, &apres).0 < SEUIL_STABLE {
            return Ok(apres);
        }
        avant = apres;
    }
    Ok(avant)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::gestes::Echec;

    fn blanc(w: usize, h: usize) -> Image {
        Image { w, h, rgb: vec![255; w * h * 3] }
    }

    fn rectangle(image: &mut Image, (x0, y0, x1, y1): (usize, usize, usize, usize), rgb: [u8; 3]) {
        for y in y0..=y1 {
            for x in x0..=x1 {
                image.rgb[(y * image.w + x) * 3..][..3].copy_from_slice(&rgb);
            }
        }
    }

    #[test]
    fn gris_comme_pillow() {
        let mut image = blanc(2, 1);
        assert_eq!(image.gris(0, 0), 255);
        rectangle(&mut image, (0, 0, 0, 0), [255, 0, 0]);
        assert_eq!(image.gris(0, 0), 76);
    }

    #[test]
    fn memes_cas_que_test_lot0() {
        let base = blanc(1600, 900);
        assert_eq!(ecart(&base, &base.clone()).0, 0.0);

        let mut curseur = base.clone();
        rectangle(&mut curseur, (600, 300, 600, 318), [0, 0, 0]);
        assert!(ecart(&base, &curseur).0 < SEUIL_ECART, "un curseur de texte ne doit pas compter");

        let mut bouton = base.clone();
        rectangle(&mut bouton, (500, 300, 530, 320), [0, 0, 0]);
        let (mesure, position) = ecart(&base, &bouton);
        assert!(mesure > SEUIL_ECART);
        assert_eq!(position, (480, 300));

        let mut avatar = base.clone();
        rectangle(&mut avatar, (1500, 5, 1540, 45), [255, 0, 0]);
        assert_eq!(ecart(&base, &avatar).0, 0.0, "la barre de titre doit être ignorée");

        let mut defilement = base.clone();
        rectangle(&mut defilement, (1585, 200, 1595, 500), [128, 128, 128]);
        assert_eq!(ecart(&base, &defilement).0, 0.0, "la barre de défilement doit être ignorée");

        assert_eq!(ecart(&base, &blanc(1280, 720)).0, 1.0);
    }

    #[test]
    fn stable_rend_la_premiere_image_qui_ne_bouge_plus() {
        let mut changeante = blanc(200, 200);
        rectangle(&mut changeante, (0, 60, 150, 190), [0, 0, 0]);
        let mut images = vec![blanc(200, 200), blanc(200, 200), changeante].into_iter().rev();
        let mut capture = || Ok(images.next().unwrap());
        let image = ecran_stable(&mut capture, &Arret::default()).unwrap();
        assert_eq!(image.gris(10, 100), 255);
    }

    #[test]
    fn stable_s_arrete_sur_demande() {
        let arret = Arret::default();
        arret.declencher();
        let mut capture = || Ok(blanc(200, 200));
        assert_eq!(ecran_stable(&mut capture, &arret).err(), Some(Echec::Arret));
    }

    #[test]
    fn zone_bornee() {
        let mut image = blanc(10, 10);
        rectangle(&mut image, (2, 3, 2, 3), [0, 0, 0]);
        let zone = image.zone((2, 3, 4, 5));
        assert_eq!((zone.w, zone.h, zone.rgb.len()), (2, 2, 12));
        assert_eq!(zone.gris(0, 0), 0);
        assert_eq!(image.zone((5, 5, 99, 99)).w, 5);
    }

    #[test]
    fn apercu_reduit_par_moyenne_jamais_agrandi() {
        let mut image = blanc(1920, 1040);
        rectangle(&mut image, (0, 0, 0, 0), [0, 0, 0]);
        let apercu = image.reduire(1280);
        assert_eq!((apercu.w, apercu.h), (960, 520), "facteur 2 : 1920 ne tient pas dans 1280");
        assert_eq!(apercu.rgb[..3], [191, 191, 191], "un pixel noir sur quatre");
        assert_eq!(blanc(800, 600).reduire(1280).w, 800);
    }

    #[test]
    fn png_lisible() {
        let png = blanc(4, 2).png().unwrap();
        assert_eq!(&png[1..4], b"PNG");
    }
}
