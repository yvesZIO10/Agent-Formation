<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

/**
 * The software the agent opens for a request. `WEB` needs an address. `APPLICATION` is any other
 * software of the company, named freely by the creator or given by its location: the agent finds it
 * among what is installed on the workstation (decided on 10/11, no closed list).
 */
enum TrainingSoftware: string
{
    case WORD = 'word';
    case EXCEL = 'excel';
    case POWERPOINT = 'powerpoint';
    case ACCESS = 'access';
    case WEB = 'web';
    case APPLICATION = 'application';
    /** Une leçon 2D animée rendue côté serveur avec HyperFrames (PR 3). */
    case ANIMATION_2D = 'animation_2d';
    /** Une vidéo brute importée (machine, geste terrain, démo) analysée par le moteur de visionnage IA. */
    case INGESTED_VIDEO = 'ingested_video';
}
