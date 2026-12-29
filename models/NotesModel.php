<?php
/** Notes Model */
class NotesModel {
    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    /** Add a new note to an application. */
    public function addNote($applicationId, $adminId, $adminEmail, $noteText) {
        $stmt = $this->db->prepare(
            "INSERT INTO application_notes (application_id, admin_id, admin_email_snapshot, note_text) 
             VALUES (:app_id, :admin_id, :admin_email, :text)"
        );
        $stmt->execute([
            'app_id' => $applicationId,
            'admin_id' => $adminId,
            'admin_email' => $adminEmail,
            'text' => $noteText
        ]);
        return $this->db->lastInsertId();
    }

    /** Fetch all notes for a given application, newest first. */
    public function getNotesByApplication($applicationId) {
        $stmt = $this->db->prepare(
            "SELECT * FROM application_notes 
             WHERE application_id = :app_id 
             ORDER BY created_at DESC"
        );
        $stmt->execute(['app_id' => $applicationId]);
        return $stmt->fetchAll();
    }
}