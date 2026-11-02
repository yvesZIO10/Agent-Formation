<?php

namespace Presentation\AccessControls;

enum Permission
{
    /** Every member: owner, admin, creator, learner. */
    case WORKSPACE_READ;
    /** Owner, admin, creator. */
    case TEAM_READ;
    /** Owner, admin, creator: asking for a training, deciding on its scenario. */
    case TRAINING_REQUEST;
    /** Owner, admin: configuration, teams, invitations, members. */
    case WORKSPACE_MANAGE;
    /** Owner: subscription, orders, deletion, transfer. */
    case WORKSPACE_OWNER;
}
