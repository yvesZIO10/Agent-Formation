//! Arrêt d'urgence et gestes humains, portés de `spike/etape-0/run.py`.
//! Tout passe par le trait `Poste` : les tests ne touchent jamais à la vraie souris.
use std::fmt::Display;
use std::path::Path;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::thread;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use crate::ecran::Image;
use crate::rejeu::{Action, Etape, Tache};

const PAS_SOURIS: f64 = 0.008;
#[cfg(not(test))]
const ATTENTE_FOCUS: f64 = 1.0; // une fenêtre passagère reste moins d'une à deux secondes
#[cfg(test)]
const ATTENTE_FOCUS: f64 = 0.0;
const ESSAIS_FOCUS: usize = 4;

#[derive(Debug, PartialEq)]
pub enum Echec {
    /// Ctrl+Alt+Q : immédiat et définitif.
    Arret,
    /// Panne qui ne se règle pas toute seule : clé refusée, fichier absent.
    Banc(String),
    /// Panne passagère : vol de focus, OpenScreen muet. La prise se relance depuis le départ.
    Relance(String),
}
pub type R<T> = Result<T, Echec>;

pub fn banc(e: impl Display) -> Echec {
    Echec::Banc(e.to_string())
}

/// Le drapeau d'arrêt, partagé par tous les fils. `action` part à l'instant du déclenchement,
/// même si la boucle attend une réponse réseau : c'est elle qui coupe la prise.
#[derive(Clone, Default)]
pub struct Arret(Arc<Interne>);

#[derive(Default)]
struct Interne {
    demande: AtomicBool,
    action: Mutex<Option<Box<dyn FnOnce() + Send>>>,
}

impl Arret {
    pub fn declencher(&self) {
        self.0.demande.store(true, Ordering::SeqCst);
        if let Some(action) = self.0.action.lock().unwrap().take() {
            action();
        }
    }

    pub fn a_l_arret(&self, action: Box<dyn FnOnce() + Send>) {
        let mut place = self.0.action.lock().unwrap(); // tenu pendant la lecture : `declencher` ne peut pas passer entre les deux
        if self.0.demande.load(Ordering::SeqCst) {
            action();
        } else {
            *place = Some(action);
        }
    }

    pub fn retirer(&self) {
        self.0.action.lock().unwrap().take();
    }

    pub fn garde(&self) -> R<()> {
        if self.0.demande.load(Ordering::SeqCst) {
            return Err(Echec::Arret);
        }
        Ok(())
    }

    /// Une attente que l'arrêt interrompt, vérifiée une dernière fois à la fin.
    pub fn pause(&self, secondes: f64) -> R<()> {
        let fin = Instant::now() + Duration::from_secs_f64(secondes);
        loop {
            self.garde()?;
            let reste = fin.saturating_duration_since(Instant::now());
            if reste.is_zero() {
                return Ok(());
            }
            thread::sleep(reste.min(Duration::from_millis(10)));
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Bouton {
    Gauche,
    Droit,
}

pub struct Fenetre {
    pub hwnd: isize,
    pub pid: u32,
}

/// Ce que le rejeu demande à la machine. Une vraie implémentation (`poste::Reel`), une fausse pour les tests.
pub trait Poste {
    fn taille(&self) -> (i32, i32);
    fn position(&self) -> (i32, i32);
    fn deplacer(&mut self, x: i32, y: i32);
    fn bouton(&mut self, bouton: Bouton, bas: bool);
    fn touche(&mut self, vk: u16, bas: bool);
    fn unicode(&mut self, unite: u16, haut: bool);
    fn molette(&mut self, crans: i32, horizontale: bool);
    fn vk_de(&self, car: char) -> u16;
    /// Le logiciel piloté est-il toujours devant, et aucune entrée n'a-t-elle été retenue depuis le dernier appel ?
    fn devant(&mut self) -> R<()>;
    /// Remet le logiciel devant, sans aucune entrée.
    fn activer(&mut self, fenetre: &Fenetre);
    fn ouverte(&self, fenetre: &Fenetre) -> bool;
    /// Le dernier clic de l'expert depuis l'appel précédent (C14). Lecture seule.
    fn dernier_clic(&mut self) -> Option<(i32, i32)>;
    /// C14 : la consigne et « J'ai terminé » restent sous les yeux de l'expert, hors des captures. `fermer` les retire.
    fn consigne(&mut self, texte: &str) -> R<()>;
    /// L'expert a cliqué « J'ai terminé ».
    fn termine(&self) -> bool;
    fn capture(&mut self) -> R<Image>;
    fn ouvrir(&mut self, tache: &Tache, document: Option<&Path>) -> R<Fenetre>;
    fn titre(&self, fenetre: &Fenetre) -> String;
    fn fermer(&mut self, fenetre: &Fenetre, tache: &Tache) -> R<()>;
    /// Le chemin du curseur d'une prise pilotée de l'intérieur, que la vraie souris n'a pas suivi : OpenScreen
    /// le redessine (`setPointerTrack`). Vide avec la vraie souris, qu'OpenScreen enregistre lui-même.
    fn pointeur(&mut self) -> Vec<serde_json::Value> {
        Vec::new()
    }
}

/// Une autre fenêtre est devant : aucune entrée ne part vers elle. On lui laisse le temps de partir,
/// puis on remet le logiciel devant. Rend vrai s'il y a eu vol : l'écran a pu changer, le prochain regard le dira.
pub fn ramener(poste: &mut impl Poste, arret: &Arret, fenetre: &Fenetre) -> R<bool> {
    let mut vol = poste.devant();
    if vol.is_ok() {
        return Ok(false);
    }
    for _ in 0..ESSAIS_FOCUS {
        arret.pause(ATTENTE_FOCUS)?;
        if poste.devant().is_ok() {
            return Ok(true);
        }
        poste.activer(fenetre);
        arret.pause(0.3)?;
        vol = poste.devant();
        if vol.is_ok() {
            return Ok(true);
        }
    }
    vol.map(|_| true)
}

fn pret(poste: &mut impl Poste, arret: &Arret) -> R<()> {
    arret.garde()?;
    poste.devant()
}

pub fn horloge() -> f64 {
    SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_secs_f64()
}

fn uniforme(a: f64, b: f64) -> f64 {
    a + fastrand::f64() * (b - a)
}

fn arrondi(v: f64) -> i32 {
    v.round_ties_even() as i32
}

/// Trajet de souris : une courbe légère, qui accélère puis ralentit, en 0,35 à 0,9 s.
/// `courbe` est tirée entre -0,12 et 0,12.
pub fn trajet(depart: (i32, i32), cible: (i32, i32), courbe: f64) -> Vec<(i32, i32)> {
    let (x0, y0) = (depart.0 as f64, depart.1 as f64);
    let (x1, y1) = (cible.0 as f64, cible.1 as f64);
    let distance = (x1 - x0).hypot(y1 - y0);
    let duree = (0.35 + distance / 2000.0).min(0.9);
    let pas = ((duree / PAS_SOURIS) as usize).max(2);
    let ecart = courbe * distance;
    let cx = (x0 + x1) / 2.0 - ecart * (y1 - y0) / distance.max(1.0);
    let cy = (y0 + y1) / 2.0 + ecart * (x1 - x0) / distance.max(1.0);
    (1..=pas)
        .map(|i| {
            let t = i as f64 / pas as f64;
            let t = t * t * (3.0 - 2.0 * t);
            let (a, b, c) = ((1.0 - t) * (1.0 - t), 2.0 * (1.0 - t) * t, t * t);
            (arrondi(a * x0 + b * cx + c * x1), arrondi(a * y0 + b * cy + c * y1))
        })
        .collect()
}

fn vk(nom: &str) -> Option<u16> {
    Some(match nom {
        "return" | "enter" => 0x0D,
        "tab" => 0x09,
        "escape" | "esc" => 0x1B,
        "backspace" => 0x08,
        "delete" => 0x2E,
        "home" => 0x24,
        "end" => 0x23,
        "page_up" | "pageup" => 0x21,
        "page_down" | "pagedown" => 0x22,
        "left" => 0x25,
        "up" => 0x26,
        "right" => 0x27,
        "down" => 0x28,
        "space" => 0x20,
        "ctrl" | "control" => 0x11,
        "shift" => 0x10,
        "alt" => 0x12,
        "win" | "super" => 0x5B,
        _ => match nom.strip_prefix('f')?.parse::<u16>().ok()? {
            n @ 1..=12 => 0x6F + n,
            _ => return None,
        },
    })
}

fn codes_touches(texte: &str, vk_de: impl Fn(char) -> u16) -> R<Vec<u16>> {
    let nom = texte.to_lowercase();
    nom.trim()
        .split('+')
        .map(|partie| {
            let mut cars = partie.chars();
            match (vk(partie), cars.next(), cars.next()) {
                (Some(code), ..) => Ok(code),
                (None, Some(car), None) => Ok(vk_de(car)),
                _ => Err(Echec::Banc(format!("touche inconnue : {texte}"))),
            }
        })
        .collect()
}

fn combo(poste: &mut impl Poste, arret: &Arret, texte: &str) -> R<()> {
    pret(poste, arret)?;
    let codes = codes_touches(texte, |car| poste.vk_de(car))?;
    for &code in &codes {
        poste.touche(code, true);
    }
    for &code in codes.iter().rev() {
        poste.touche(code, false); // Toujours, même si la fenêtre a changé : une touche ne reste jamais enfoncée.
    }
    poste.devant()
}

fn taper(poste: &mut impl Poste, arret: &Arret, texte: &str) -> R<()> {
    for car in texte.chars() {
        pret(poste, arret)?;
        // Entrée et Tab sont des touches, pas des caractères : dans un tableau, seule la touche Tab change de cellule
        // (essai du 11/11, un tableau Word saisi d'un bloc restait dans la première cellule).
        if let Some(touche) = match car {
            '\n' => Some("return"),
            '\t' => Some("tab"),
            _ => None,
        } {
            combo(poste, arret, touche)?;
            continue;
        }
        for unite in car.encode_utf16(&mut [0; 2]) {
            poste.unicode(*unite, false);
            poste.unicode(*unite, true);
        }
        let ponctuation = if " .,:(".contains(car) { 0.1 } else { 0.0 };
        arret.pause(uniforme(0.05, 0.12) + ponctuation)?;
    }
    Ok(())
}

fn cliquer(poste: &mut impl Poste, arret: &Arret, action: Action, cible: (i64, i64), premier_clic: &mut Option<f64>) -> R<()> {
    pret(poste, arret)?;
    let (w, h) = poste.taille();
    if !(0..w as i64).contains(&cible.0) || !(0..h as i64).contains(&cible.1) {
        return Err(Echec::Banc(format!("coordonnées hors de l'écran : {cible:?}")));
    }
    let cible = (cible.0 as i32, cible.1 as i32);
    for (x, y) in trajet(poste.position(), cible, uniforme(-0.12, 0.12)) {
        pret(poste, arret)?;
        poste.deplacer(x, y);
        arret.pause(PAS_SOURIS)?;
    }
    // Office ignore un clic sur un élément qu'il n'a pas encore vu survolé. Un geste lent déclenche
    // en plus l'aperçu en direct de Word : on attend qu'il soit passé.
    arret.pause(uniforme(0.8, 1.0))?;
    premier_clic.get_or_insert_with(horloge);
    let (bouton, nombre) = match action {
        Action::DoubleClick => (Bouton::Gauche, 2),
        Action::TripleClick => (Bouton::Gauche, 3),
        Action::RightClick => (Bouton::Droit, 1),
        _ => (Bouton::Gauche, 1),
    };
    for _ in 0..nombre {
        pret(poste, arret)?;
        poste.bouton(bouton, true);
        // Un doigt reste enfoncé un instant. Jamais interrompu : le bouton doit remonter.
        thread::sleep(Duration::from_secs_f64(uniforme(0.06, 0.1)));
        poste.bouton(bouton, false);
        thread::sleep(Duration::from_millis(30));
    }
    poste.devant()
}

/// Glisser comme une main (essai Paint du 10/11) : jusqu'au départ, bouton enfoncé, jusqu'à l'arrivée, bouton
/// relâché. Une fois le bouton enfoncé, le geste va jusqu'au bout : un bouton resté enfoncé bloquerait le poste.
pub fn glisser(
    poste: &mut impl Poste,
    arret: &Arret,
    depart: (i64, i64),
    arrivee: (i64, i64),
    premier_clic: &mut Option<f64>,
) -> R<()> {
    pret(poste, arret)?;
    let (w, h) = poste.taille();
    for p in [depart, arrivee] {
        if !(0..w as i64).contains(&p.0) || !(0..h as i64).contains(&p.1) {
            return Err(Echec::Banc(format!("coordonnées hors de l'écran : {p:?}")));
        }
    }
    let (depart, arrivee) = ((depart.0 as i32, depart.1 as i32), (arrivee.0 as i32, arrivee.1 as i32));
    for (x, y) in trajet(poste.position(), depart, uniforme(-0.12, 0.12)) {
        pret(poste, arret)?;
        poste.deplacer(x, y);
        arret.pause(PAS_SOURIS)?;
    }
    arret.pause(uniforme(0.4, 0.6))?;
    premier_clic.get_or_insert_with(horloge);
    poste.bouton(Bouton::Gauche, true);
    thread::sleep(Duration::from_millis(80));
    for (x, y) in trajet(depart, arrivee, 0.0) {
        poste.deplacer(x, y);
        thread::sleep(Duration::from_secs_f64(PAS_SOURIS * 2.0));
    }
    thread::sleep(Duration::from_millis(80));
    poste.bouton(Bouton::Gauche, false);
    poste.devant()
}

/// Exécute une étape du guide à la position lue par le regard.
pub fn executer(
    poste: &mut impl Poste,
    arret: &Arret,
    etape: &Etape,
    cible: (i64, i64),
    premier_clic: &mut Option<f64>,
) -> R<()> {
    match etape.action {
        Action::Type => taper(poste, arret, &etape.valeur)?,
        Action::Key => combo(poste, arret, &etape.valeur)?,
        clic => cliquer(poste, arret, clic, cible, premier_clic)?,
    }
    arret.pause(0.15)
}

#[cfg(test)]
pub mod faux {
    use super::*;

    #[derive(Clone, Debug, PartialEq)]
    pub enum Ev {
        Bas(Bouton),
        Haut(Bouton),
        Touche(u16, bool),
        Unicode(u16, bool),
        Molette(i32),
    }

    /// Un poste en mémoire : il note les entrées et n'en injecte aucune.
    pub struct FauxPoste {
        pub souris: (i32, i32),
        pub trace: Vec<(i32, i32)>,
        pub evs: Vec<(Instant, Ev)>,
        pub arrivee: Option<Instant>,
        pub image: Image,
        pub fermetures: usize,
        pub arret_au_pas: Option<(usize, Arret)>,
        /// Combien d'appels de `devant` trouvent une autre fenêtre, et l'activation la chasse-t-elle ?
        pub vol: usize,
        pub vol_tenace: bool,
        /// Le vol ne commence qu'à la première lecture des clics, une fois le logiciel ouvert.
        pub vol_au_clic: usize,
        pub activations: usize,
        /// Les écrans à venir, le dernier reste.
        pub ecrans: Vec<Image>,
        pub tours_ouverte: usize,
        pub clic: Option<(i32, i32)>,
        pub consigne: Option<String>,
        /// L'expert clique « J'ai terminé » quand il reste ce nombre de tours.
        pub termine_a: Option<usize>,
        /// Le curseur d'un navigateur piloté de l'intérieur.
        pub pointeur: Vec<serde_json::Value>,
    }

    impl FauxPoste {
        pub fn nouveau() -> Self {
            let image = Image { w: 200, h: 200, rgb: vec![255; 120_000] };
            Self {
                souris: (0, 0),
                trace: vec![],
                evs: vec![],
                arrivee: None,
                image,
                fermetures: 0,
                arret_au_pas: None,
                vol: 0,
                vol_tenace: false,
                vol_au_clic: 0,
                activations: 0,
                ecrans: vec![],
                tours_ouverte: 0,
                clic: None,
                consigne: None,
                termine_a: None,
                pointeur: vec![],
            }
        }
        pub fn evs(&self) -> Vec<Ev> {
            self.evs.iter().map(|e| e.1.clone()).collect()
        }
    }

    impl Poste for FauxPoste {
        fn taille(&self) -> (i32, i32) {
            (1920, 1080)
        }
        fn position(&self) -> (i32, i32) {
            self.souris
        }
        fn deplacer(&mut self, x: i32, y: i32) {
            self.souris = (x, y);
            self.trace.push((x, y));
            self.arrivee = Some(Instant::now());
            if let Some((pas, arret)) = &self.arret_au_pas
                && self.trace.len() == *pas
            {
                arret.declencher();
            }
        }
        fn bouton(&mut self, bouton: Bouton, bas: bool) {
            self.evs.push((Instant::now(), if bas { Ev::Bas(bouton) } else { Ev::Haut(bouton) }));
        }
        fn touche(&mut self, vk: u16, bas: bool) {
            self.evs.push((Instant::now(), Ev::Touche(vk, bas)));
        }
        fn unicode(&mut self, unite: u16, haut: bool) {
            self.evs.push((Instant::now(), Ev::Unicode(unite, haut)));
        }
        fn molette(&mut self, crans: i32, _: bool) {
            self.evs.push((Instant::now(), Ev::Molette(crans)));
        }
        fn vk_de(&self, car: char) -> u16 {
            car.to_ascii_uppercase() as u16
        }
        fn devant(&mut self) -> R<()> {
            if self.vol == 0 {
                return Ok(());
            }
            self.vol -= 1;
            Err(Echec::Relance("fenêtre devant : pid 9 « Terminal »".into()))
        }
        fn activer(&mut self, _: &Fenetre) {
            self.activations += 1;
            if !self.vol_tenace {
                self.vol = 0;
            }
        }
        fn ouverte(&self, _: &Fenetre) -> bool {
            self.tours_ouverte > 0
        }
        fn dernier_clic(&mut self) -> Option<(i32, i32)> {
            self.tours_ouverte = self.tours_ouverte.saturating_sub(1);
            self.vol += std::mem::take(&mut self.vol_au_clic);
            self.clic.take()
        }
        fn consigne(&mut self, texte: &str) -> R<()> {
            self.consigne = Some(texte.into());
            Ok(())
        }
        fn termine(&self) -> bool {
            self.termine_a.is_some_and(|n| self.tours_ouverte <= n)
        }
        fn capture(&mut self) -> R<Image> {
            if !self.ecrans.is_empty() {
                self.image = self.ecrans.remove(0);
            }
            Ok(self.image.clone())
        }
        fn ouvrir(&mut self, _: &Tache, _: Option<&Path>) -> R<Fenetre> {
            Ok(Fenetre { hwnd: 1, pid: 1 })
        }
        fn titre(&self, _: &Fenetre) -> String {
            "tache-word-01.docx - Word, un titre plus long".into()
        }
        fn fermer(&mut self, _: &Fenetre, _: &Tache) -> R<()> {
            self.fermetures += 1;
            Ok(())
        }

        fn pointeur(&mut self) -> Vec<serde_json::Value> {
            std::mem::take(&mut self.pointeur)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::faux::*;
    use super::*;

    fn etape(action: Action, valeur: &str) -> Etape {
        Etape {
            action,
            cible: String::new(),
            valeur: valeur.into(),
            avant: String::new(),
            attendu: String::new(),
            facultative: false,
            irreversible: false,
        }
    }

    fn declencher_apres(arret: &Arret, ms: u64) {
        let arret = arret.clone();
        thread::spawn(move || {
            thread::sleep(Duration::from_millis(ms));
            arret.declencher();
        });
    }

    #[test]
    fn trajet_finit_sur_la_cible_et_se_voit() {
        let points = trajet((0, 0), (1000, 500), 0.1);
        assert_eq!(*points.last().unwrap(), (1000, 500));
        assert!(points.len() > 40);
        assert_eq!(*trajet((5, 5), (5, 5), 0.1).last().unwrap(), (5, 5));
    }

    #[test]
    fn trajet_reproduit_le_spike() {
        // Même calcul que run.trajet pour (0,0) -> (100,0) avec un écart de 0 : une droite adoucie.
        let points = trajet((0, 0), (100, 0), 0.0);
        assert_eq!(points.len(), 49); // int(0,4 / 0,008) moins l'arrondi flottant du calcul
        assert!(points.iter().all(|p| p.1 == 0));
        assert!(points[3].0 - points[2].0 < points[24].0 - points[23].0, "accélère puis ralentit");
    }

    #[test]
    fn clic_passe_par_l_arret_sur_la_cible() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        executer(&mut p, &arret, &etape(Action::LeftClick, ""), (300, 200), &mut premier).unwrap();
        assert_eq!(p.souris, (300, 200));
        assert_eq!(p.evs(), [Ev::Bas(Bouton::Gauche), Ev::Haut(Bouton::Gauche)]);
        let arret_cible = p.evs[0].0 - p.arrivee.unwrap();
        assert!(arret_cible >= Duration::from_millis(800) && arret_cible < Duration::from_millis(1500), "{arret_cible:?}");
        let tenu = p.evs[1].0 - p.evs[0].0;
        assert!(tenu >= Duration::from_millis(60) && tenu < Duration::from_millis(200), "{tenu:?}");
        assert!(premier.is_some());
    }

    #[test]
    fn glisser_enfonce_au_depart_et_relache_a_l_arrivee() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        glisser(&mut p, &arret, (100, 100), (400, 250), &mut premier).unwrap();
        assert_eq!(p.evs(), [Ev::Bas(Bouton::Gauche), Ev::Haut(Bouton::Gauche)]);
        assert_eq!(p.souris, (400, 250));
        let enfonce = p.evs[0].0;
        assert!(p.evs[1].0 - enfonce >= Duration::from_millis(160), "le trait se voit : il prend du temps");
        assert!(matches!(glisser(&mut p, &arret, (1, 1), (5000, 1), &mut premier), Err(Echec::Banc(_))), "arrivée hors de l'écran");
        assert_eq!(p.evs().len(), 2, "rien n'est enfoncé quand un point est hors de l'écran");
    }

    #[test]
    fn double_triple_et_clic_droit() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        executer(&mut p, &arret, &etape(Action::TripleClick, ""), (1, 1), &mut premier).unwrap();
        assert_eq!(p.evs().len(), 6);
        p.evs.clear();
        executer(&mut p, &arret, &etape(Action::RightClick, ""), (1, 1), &mut premier).unwrap();
        assert_eq!(p.evs(), [Ev::Bas(Bouton::Droit), Ev::Haut(Bouton::Droit)]);
    }

    #[test]
    fn coordonnees_hors_ecran_refusees() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        let etape = etape(Action::LeftClick, "");
        assert!(matches!(executer(&mut p, &arret, &etape, (1920, 3), &mut premier), Err(Echec::Banc(_))));
        assert!(p.trace.is_empty());
    }

    #[test]
    fn frappe_irreguliere_et_accents() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        let debut = Instant::now();
        executer(&mut p, &arret, &etape(Action::Type, "é b\n"), (0, 0), &mut premier).unwrap();
        // 3 caractères à 50-120 ms, dont une espace à +100 ms.
        assert!(debut.elapsed() >= Duration::from_millis(250), "{:?}", debut.elapsed());
        assert_eq!(
            p.evs(),
            [
                Ev::Unicode(0xE9, false),
                Ev::Unicode(0xE9, true),
                Ev::Unicode(0x20, false),
                Ev::Unicode(0x20, true),
                Ev::Unicode(0x62, false),
                Ev::Unicode(0x62, true),
                Ev::Touche(0x0D, true),
                Ev::Touche(0x0D, false),
            ]
        );
    }

    #[test]
    fn tabulation_frappee_comme_la_touche_tab() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        executer(&mut p, &arret, &etape(Action::Type, "a\tb"), (0, 0), &mut premier).unwrap();
        assert_eq!(
            p.evs(),
            [
                Ev::Unicode(0x61, false),
                Ev::Unicode(0x61, true),
                Ev::Touche(0x09, true),
                Ev::Touche(0x09, false),
                Ev::Unicode(0x62, false),
                Ev::Unicode(0x62, true),
            ]
        );
    }

    #[test]
    fn caractere_hors_bmp_en_deux_unites() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        executer(&mut p, &arret, &etape(Action::Type, "😀"), (0, 0), &mut premier).unwrap();
        assert_eq!(p.evs().len(), 4);
    }

    #[test]
    fn raccourci_presse_puis_relache_a_l_envers() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        executer(&mut p, &arret, &etape(Action::Key, "Ctrl+S"), (0, 0), &mut premier).unwrap();
        assert_eq!(p.evs(), [Ev::Touche(0x11, true), Ev::Touche(0x53, true), Ev::Touche(0x53, false), Ev::Touche(0x11, false)]);
        assert!(premier.is_none(), "seul un clic cale l'horloge de la vidéo");
    }

    #[test]
    fn touches_du_spike() {
        let codes = |t| codes_touches(t, |c| c as u16).unwrap();
        assert_eq!(codes("page_down"), [0x22]);
        assert_eq!(codes("f12"), [0x7B]);
        assert_eq!(codes(" ctrl+shift+a "), [0x11, 0x10, 0x61]);
        assert!(codes_touches("touche_magique", |c| c as u16).is_err());
        assert!(codes_touches("f13", |c| c as u16).is_err());
    }

    #[test]
    fn arret_coupe_le_trajet_sans_clic() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        declencher_apres(&arret, 100);
        let debut = Instant::now();
        let r = executer(&mut p, &arret, &etape(Action::LeftClick, ""), (1800, 900), &mut premier);
        assert_eq!(r, Err(Echec::Arret));
        assert!(debut.elapsed() < Duration::from_millis(400), "{:?}", debut.elapsed());
        assert_ne!(p.souris, (1800, 900));
        assert!(p.evs.is_empty());
    }

    #[test]
    fn arret_pendant_l_attente_sur_la_cible_empeche_le_clic() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        declencher_apres(&arret, 700); // le trajet court dure 0,35 s, l'attente au moins 0,8 s
        let r = executer(&mut p, &arret, &etape(Action::LeftClick, ""), (10, 10), &mut premier);
        assert_eq!(r, Err(Echec::Arret));
        assert_eq!(p.souris, (10, 10));
        assert!(p.evs.is_empty());
    }

    #[test]
    fn arret_coupe_la_frappe_sans_touche_enfoncee() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        declencher_apres(&arret, 150);
        let texte = "x".repeat(200);
        assert_eq!(executer(&mut p, &arret, &etape(Action::Type, &texte), (0, 0), &mut premier), Err(Echec::Arret));
        assert!(p.evs.len() < 20);
        assert_eq!(p.evs.len() % 2, 0, "chaque touche descendue remonte");
    }

    #[test]
    fn vol_de_focus_pas_d_entree_et_pas_d_arret_d_urgence() {
        let (mut p, arret, mut premier) = (FauxPoste::nouveau(), Arret::default(), None);
        p.vol = 1;
        let r = executer(&mut p, &arret, &etape(Action::LeftClick, ""), (10, 10), &mut premier);
        assert!(matches!(r, Err(Echec::Relance(_))), "{r:?}");
        assert!(p.trace.is_empty() && p.evs.is_empty(), "aucune entrée");
        assert_eq!(arret.garde(), Ok(()), "une fenêtre passagère n'est pas un Ctrl+Alt+Q");

        p.vol = 1;
        let r = executer(&mut p, &arret, &etape(Action::Key, "ctrl+s"), (0, 0), &mut premier);
        assert!(matches!(r, Err(Echec::Relance(_))));
        assert!(p.evs.is_empty());
    }

    #[test]
    fn fenetre_passagere_reprise_sans_entree() {
        let (mut p, arret) = (FauxPoste::nouveau(), Arret::default());
        let fenetre = Fenetre { hwnd: 1, pid: 1 };
        assert_eq!(ramener(&mut p, &arret, &fenetre), Ok(false), "rien à faire");
        assert_eq!(p.activations, 0);

        p.vol = 1;
        assert_eq!(ramener(&mut p, &arret, &fenetre), Ok(true), "partie d'elle-même");
        assert_eq!(p.activations, 0);

        p.vol = 2;
        assert_eq!(ramener(&mut p, &arret, &fenetre), Ok(true), "reprise du focus");
        assert_eq!(p.activations, 1);
        assert!(p.evs.is_empty() && p.trace.is_empty());

        p.vol = 100;
        p.vol_tenace = true;
        assert!(matches!(ramener(&mut p, &arret, &fenetre), Err(Echec::Relance(_))), "elle reste : on abandonne sans agir");
        assert!(p.evs.is_empty());
    }

    #[test]
    fn ctrl_alt_q_prime_sur_le_vol() {
        let (mut p, arret) = (FauxPoste::nouveau(), Arret::default());
        p.vol = 100;
        arret.declencher();
        assert_eq!(ramener(&mut p, &arret, &Fenetre { hwnd: 1, pid: 1 }), Err(Echec::Arret));
        assert_eq!(p.activations, 0);
    }

    #[test]
    fn action_d_arret_lancee_une_fois_meme_tardive() {
        use std::sync::atomic::AtomicUsize;
        let compte = Arc::new(AtomicUsize::new(0));
        let arret = Arret::default();
        let c = compte.clone();
        arret.a_l_arret(Box::new(move || {
            c.fetch_add(1, Ordering::SeqCst);
        }));
        arret.declencher();
        arret.declencher();
        assert_eq!(compte.load(Ordering::SeqCst), 1);
        let c = compte.clone();
        arret.a_l_arret(Box::new(move || {
            c.fetch_add(1, Ordering::SeqCst);
        }));
        assert_eq!(compte.load(Ordering::SeqCst), 2, "déjà arrêté : l'action part tout de suite");
    }
}
