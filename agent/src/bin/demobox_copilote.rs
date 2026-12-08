//! Lot 16, PR 16.3 : Point d'entrée MSIX dédié « DemoBox Copilote (Poste Apprenant) ».
//!
//! Ce binaire est compilé indépendamment de `agent-formation.exe` : il n'embarque ni
//! `servir_installe`, ni `explorer`, ni `rejeu`, ni `gestes`. Lancé sans argument par la
//! `StartupTask` MSIX ou la tuile Démarrer Windows, il lance uniquement `copilote::demarrer`
//! en lisant `DEMOBOX_COPILOT_URL`/`DEMOBOX_COPILOT_KEY` ou `%LOCALAPPDATA%\DemoBox\copilote.json`.
#![windows_subsystem = "windows"]

#[path = "../copilote.rs"]
mod copilote;
#[path = "../pii.rs"]
mod pii;

use std::process::ExitCode;

fn main() -> ExitCode {
    unsafe {
        windows_sys::Win32::System::Console::AttachConsole(
            windows_sys::Win32::System::Console::ATTACH_PARENT_PROCESS,
        );
    }
    let args: Vec<String> = std::env::args().skip(1).collect();
    match copilote::demarrer(&args) {
        Ok(true) => ExitCode::SUCCESS,
        Ok(false) => ExitCode::from(1),
        Err(err) => {
            eprintln!("Erreur DemoBox Copilote : {err}");
            ExitCode::from(1)
        }
    }
}
