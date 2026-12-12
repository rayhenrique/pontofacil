<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Armazenamento Privado de Anexos de Tratamento (LGPD Art. 5º, II e Art. 46)
    |--------------------------------------------------------------------------
    |
    | Todos os anexos médicos e comprovantes de tratamento devem residir
    | exclusivamente no disco privado (storage/app/private) e ser servidos via
    | rota autenticada e autorizada, sem fallback para o disco público.
    |
    | A delegação de acesso clínico é controlada exclusivamente em banco pela
    | tabela auditada `clinical_access_grants` (sem override por variáveis .env).
    |
    */
    'private_attachment_disk' => 'local',
    'legacy_public_disk' => 'public',
    'attachment_directory' => 'treatment_attachments',
];
