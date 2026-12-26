<?php

return [
    /*
    | The AI workspace, the Classic/AI switch, the Ctrl/Cmd+K command bar and the
    | "Ask Grove" panel. Off: none of them render and their routes are 404, and
    | the Classic workspace is exactly as before.
    */
    'enabled' => (bool) env('AI_WORKSPACE_ENABLED', false),
];
