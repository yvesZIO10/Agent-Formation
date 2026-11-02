<?php

namespace Presentation\AccessControls;

enum Permission
{
    case DELETE;
    case EDIT;
    case READ;

    case WORKSPACE_READ;
    case WORKSPACE_MANAGE;
    case WORKSPACE_OWNER;
    case WORK_FOLDER_READ;
    case WORK_FOLDER_EDIT;
    case WORK_FOLDER_DELETE;
    case PROGRESSION_READ;
    case PROGRESSION_EDIT;
    case PROGRESSION_DELETE;
    case LIBRARY_ITEM_DELETE;
    case LIBRARY_ITEM_COMMENT;
    case LIBRARY_ITEM_EDIT;
    case LIBRARY_ITEM_READ;
    case VOICE_DELETE;
    case VOICE_EDIT;
    case VOICE_USE;
    case ASSISTANT_DELETE;
    case ASSISTANT_EDIT;
    case ASSISTANT_USE;
    case PRESET_DELETE;
    case PRESET_EDIT;
    case PRESET_READ;
    case PRESET_USE;
}
