ALTER TABLE activity_learning_sources RENAME INDEX fk_activity_learning_sources_user TO IDX_F2B93C63A76ED395
ALTER TABLE agent_work_dependency DROP FOREIGN KEY FK_6AB0083EBE6CAE90
ALTER TABLE agent_work_event DROP FOREIGN KEY FK_6213A087BE6CAE90
ALTER TABLE assistant CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL, CHANGE category_id category_id BINARY(16) DEFAULT NULL
ALTER TABLE assistant RENAME INDEX idx_assistant_category TO IDX_C2997CD112469DE2
ALTER TABLE assistant RENAME INDEX idx_assistant_deleted_by TO IDX_C2997CD1FCF2A97A
ALTER TABLE assistant_skill DROP FOREIGN KEY FK_ASSISTANT_SKILL_ASSISTANT
ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT
ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_SKILL
ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_USER
ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_WORKSPACE
ALTER TABLE client_presentation CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL, CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL
ALTER TABLE client_presentation RENAME INDEX fk_client_presentation_folder TO IDX_2A6C4A92162CB942
ALTER TABLE client_presentation RENAME INDEX fk_client_presentation_user TO IDX_2A6C4A92A76ED395
ALTER TABLE client_presentation RENAME INDEX idx_client_presentation_deleted_by TO IDX_2A6C4A92FCF2A97A
ALTER TABLE client_presentation_comment CHANGE id id BINARY(16) NOT NULL, CHANGE presentation_id presentation_id BINARY(16) NOT NULL, CHANGE recipient_id recipient_id BINARY(16) DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL, CHANGE resolved_at resolved_at DATETIME DEFAULT NULL, CHANGE author_user_id author_user_id BINARY(16) DEFAULT NULL, CHANGE annotations annotations JSON DEFAULT NULL
ALTER TABLE client_presentation_comment RENAME INDEX idx_client_presentation_comment_author_user TO IDX_99A5D22EE2544CD6
ALTER TABLE client_presentation_comment RENAME INDEX idx_client_presentation_comment_recipient TO IDX_99A5D22EE92F8F78
ALTER TABLE client_presentation_recipient CHANGE id id BINARY(16) NOT NULL, CHANGE presentation_id presentation_id BINARY(16) NOT NULL, CHANGE contact_id contact_id BINARY(16) DEFAULT NULL, CHANGE sent_at sent_at DATETIME DEFAULT NULL, CHANGE opened_at opened_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL, CHANGE review_token_issued_at review_token_issued_at DATETIME DEFAULT NULL, CHANGE review_token_expires_at review_token_expires_at DATETIME DEFAULT NULL, CHANGE review_token_consumed_at review_token_consumed_at DATETIME DEFAULT NULL
ALTER TABLE client_presentation_recipient RENAME INDEX idx_client_presentation_recipient_contact TO IDX_47F3583FE7A1254A
ALTER TABLE client_presentation_recipient RENAME INDEX idx_client_presentation_recipient_presentation TO IDX_47F3583FAB627E8B
ALTER TABLE coach_generation_attempts CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE goal_id goal_id BINARY(16) NOT NULL, CHANGE session_id session_id BINARY(16) DEFAULT NULL
ALTER TABLE coach_generation_attempts RENAME INDEX fk_coach_generation_user TO IDX_BC59793DA76ED395
ALTER TABLE coach_generation_attempts RENAME INDEX idx_coach_generation_session TO IDX_BC59793D613FECDF
ALTER TABLE coach_session_feedback RENAME INDEX fk_coach_session_feedback_goal TO IDX_B7345B08667D1AFE
ALTER TABLE coach_session_feedback RENAME INDEX fk_coach_session_feedback_user TO IDX_B7345B08A76ED395
ALTER TABLE coach_sessions RENAME INDEX fk_coach_sessions_user TO IDX_E2DC8459A76ED395
ALTER TABLE composio_connection CHANGE connected_account_id connected_account_id VARCHAR(64) DEFAULT NULL
ALTER TABLE composio_connection RENAME INDEX idx_composio_connection_user TO IDX_CF78FF1AA76ED395
ALTER TABLE composio_execution RENAME INDEX fk_composio_execution_user TO IDX_EE70AA75A76ED395
ALTER TABLE data_unit CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL
ALTER TABLE data_unit RENAME INDEX idx_data_unit_deleted_by TO IDX_67F4C7B1FCF2A97A
ALTER TABLE fal_kling_voice CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE fal_kling_voice DROP INDEX UNIQ_FAL_KLING_VOICE_SOURCE, ADD INDEX IDX_FAL_KLING_VOICE_SOURCE (workspace_id, source_type, source_hash)
ALTER TABLE fal_kling_voice RENAME INDEX idx_fal_kling_voice_user TO IDX_63FC4DEAA76ED395
ALTER TABLE fal_kling_voice RENAME INDEX idx_fal_kling_voice_workspace TO IDX_63FC4DEA82D40A1F
ALTER TABLE federated_identity CHANGE subject subject VARCHAR(255) NOT NULL
ALTER TABLE federated_identity RENAME INDEX idx_federated_identity_user TO IDX_31D5D2B0A76ED395
ALTER TABLE generation_feedback CHANGE id id BINARY(16) NOT NULL, CHANGE library_item_id library_item_id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE assignee_id assignee_id BINARY(16) DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL
ALTER TABLE generation_feedback RENAME INDEX idx_generation_feedback_user TO IDX_EF0E88E4A76ED395
ALTER TABLE learning_activities RENAME INDEX fk_learning_activities_user TO IDX_66DD7053A76ED395
ALTER TABLE learning_activity_attempts RENAME INDEX fk_learning_attempts_goal TO IDX_8FD05778667D1AFE
ALTER TABLE learning_activity_attempts RENAME INDEX fk_learning_attempts_user TO IDX_8FD05778A76ED395
ALTER TABLE learning_mastery_snapshots RENAME INDEX fk_learning_mastery_user TO IDX_F6270028A76ED395
ALTER TABLE learning_memory_cards RENAME INDEX fk_learning_memory_user TO IDX_472653C6A76ED395
ALTER TABLE learning_memory_cards RENAME INDEX idx_learning_memory_source_activity TO IDX_472653C6BDBF3036
ALTER TABLE library_image_output_file RENAME INDEX uniq_image_output_file TO UNIQ_2A22FC3593CB796C
ALTER TABLE library_item CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL, CHANGE work_folder_id work_folder_id BINARY(16) DEFAULT NULL
ALTER TABLE library_item RENAME INDEX idx_library_document_file TO IDX_B9D4EF7337A4DFB0
ALTER TABLE library_item RENAME INDEX idx_library_item_deleted_by TO IDX_B9D4EF73FCF2A97A
ALTER TABLE library_item RENAME INDEX idx_library_item_work_folder TO IDX_B9D4EF7374241117
ALTER TABLE microsoft_capability_control CHANGE version version INT NOT NULL
ALTER TABLE microsoft_capability_control RENAME INDEX fk_ms_capability_connection TO IDX_A5BBC8213781B8F5
ALTER TABLE microsoft_delegated_credential CHANGE credential_version credential_version INT NOT NULL
ALTER TABLE microsoft_delegated_credential RENAME INDEX fk_ms_delegated_identity TO IDX_2158DA8EFF3ED4A8
ALTER TABLE microsoft_delegated_credential RENAME INDEX idx_ms_delegated_workspace TO IDX_2158DA8E82D40A1F
ALTER TABLE microsoft_enterprise_onboarding RENAME INDEX idx_ms_onboarding_started_by TO IDX_885885219740C9D5
ALTER TABLE microsoft_group_role_binding CHANGE group_object_id group_object_id VARCHAR(36) NOT NULL
ALTER TABLE microsoft_group_role_binding RENAME INDEX idx_ms_group_connection TO IDX_A1D72BD33781B8F5
ALTER TABLE microsoft_identity_migration_issue DROP FOREIGN KEY FK_MS_IDENTITY_MIGRATION_ISSUE
ALTER TABLE microsoft_selected_grant CHANGE site_id site_id VARCHAR(255) NOT NULL
ALTER TABLE microsoft_selected_grant RENAME INDEX idx_ms_grant_workspace TO IDX_FD1B05F382D40A1F
ALTER TABLE microsoft_tenant_connection RENAME INDEX idx_ms_tenant_workspace TO IDX_BC3463ED82D40A1F
ALTER TABLE microsoft_token_secret CHANGE aad_version aad_version INT NOT NULL, CHANGE secret_version secret_version INT NOT NULL
ALTER TABLE microsoft_token_secret RENAME INDEX idx_ms_token_workspace TO IDX_4727F40482D40A1F
ALTER TABLE microsoft_workspace_identity CHANGE object_id object_id VARCHAR(36) NOT NULL
ALTER TABLE microsoft_workspace_identity RENAME INDEX idx_ms_identity_user TO IDX_5F95FE93A76ED395
ALTER TABLE notification DROP FOREIGN KEY fk_notification_user
ALTER TABLE notification DROP FOREIGN KEY fk_notification_workspace
ALTER TABLE oauth_transaction RENAME INDEX idx_oauth_transaction_link_user TO IDX_2E16A97ADA088960
ALTER TABLE payment_webhook_event CHANGE event_id event_id VARCHAR(255) NOT NULL
ALTER TABLE preset CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL
ALTER TABLE preset RENAME INDEX idx_preset_deleted_by TO IDX_2C5FE432FCF2A97A
ALTER TABLE privacy_erasure_asset DROP FOREIGN KEY FK_PRIVACY_ERASURE_ASSET_REQUEST
ALTER TABLE privacy_erasure_outbox DROP FOREIGN KEY FK_PRIVACY_ERASURE_OUTBOX_REQUEST
ALTER TABLE product_event RENAME INDEX idx_f09e927aaa9e377a5e237e06 TO IDX_9AF271FBAA9E377A5E237E06
ALTER TABLE rag_assistant_binding CHANGE assistant_name assistant_name VARCHAR(63) NOT NULL, CHANGE data_host data_host VARCHAR(255) NOT NULL
ALTER TABLE rag_assistant_binding RENAME INDEX idx_rag_assistant_connection TO IDX_22BFFB07DD03F01
ALTER TABLE rag_remote_document CHANGE provider_file_id provider_file_id VARCHAR(128) NOT NULL, CHANGE tenant_id tenant_id VARCHAR(36) NOT NULL, CHANGE site_id site_id VARCHAR(255) NOT NULL, CHANGE drive_id drive_id VARCHAR(255) NOT NULL, CHANGE item_id item_id VARCHAR(255) NOT NULL, CHANGE content_hash content_hash VARCHAR(64) NOT NULL
ALTER TABLE rag_remote_document RENAME INDEX fk_rag_document_binding TO IDX_170762DF4AC8159D
ALTER TABLE rag_remote_document RENAME INDEX idx_rag_document_provenance TO IDX_170762DFC24AFBDB
ALTER TABLE rag_remote_operation CHANGE provider_operation_id provider_operation_id VARCHAR(128) DEFAULT NULL, CHANGE idempotency_key idempotency_key VARCHAR(128) NOT NULL
ALTER TABLE rag_remote_operation RENAME INDEX idx_rag_operation_assistant TO IDX_B644D3C9E05387EF
ALTER TABLE rag_remote_operation RENAME INDEX idx_rag_operation_document TO IDX_B644D3C9C33F7837
ALTER TABLE rag_usage_metric RENAME INDEX idx_rag_usage_assistant TO IDX_2EDE7D7DE05387EF
ALTER TABLE rag_usage_metric RENAME INDEX idx_rag_usage_operation TO IDX_2EDE7D7D44AC3583
ALTER TABLE resource_access_grant CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE resource_id resource_id BINARY(16) NOT NULL, CHANGE principal_id principal_id BINARY(16) NOT NULL, CHANGE created_by_user_id created_by_user_id BINARY(16) DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE resource_access_grant RENAME INDEX idx_access_grant_created_by TO IDX_A5F191F97D182D95
ALTER TABLE sharepoint_binding CHANGE folder_item_id folder_item_id VARCHAR(255) NOT NULL
ALTER TABLE sharepoint_binding RENAME INDEX fk_sp_binding_drive TO IDX_B7B80F342B338BF
ALTER TABLE sharepoint_binding RENAME INDEX idx_sp_binding_site TO IDX_B7B80F35F7357AA
ALTER TABLE sharepoint_binding RENAME INDEX idx_sp_binding_workspace TO IDX_B7B80F382D40A1F
ALTER TABLE sharepoint_document_provenance CHANGE item_id item_id VARCHAR(255) NOT NULL, CHANGE source_name source_name VARCHAR(255) NOT NULL, CHANGE content_hash content_hash VARCHAR(64) NOT NULL, CHANGE application_id application_id VARCHAR(36) NOT NULL
ALTER TABLE sharepoint_document_provenance RENAME INDEX fk_sp_prov_actor TO IDX_96DEE6D510DAF24A
ALTER TABLE sharepoint_document_provenance RENAME INDEX fk_sp_prov_drive TO IDX_96DEE6D542B338BF
ALTER TABLE sharepoint_document_provenance RENAME INDEX fk_sp_prov_folder TO IDX_96DEE6D574241117
ALTER TABLE sharepoint_document_provenance RENAME INDEX fk_sp_prov_previous TO IDX_96DEE6D53CBC65BC
ALTER TABLE sharepoint_document_provenance RENAME INDEX fk_sp_prov_site TO IDX_96DEE6D55F7357AA
ALTER TABLE sharepoint_document_provenance RENAME INDEX idx_sp_provenance_binding TO IDX_96DEE6D54AC8159D
ALTER TABLE sharepoint_document_provenance RENAME INDEX idx_sp_provenance_data_unit TO IDX_96DEE6D59CB626FC
ALTER TABLE sharepoint_document_user_access RENAME INDEX idx_sp_access_document TO IDX_F2A7EBFC33F7837
ALTER TABLE sharepoint_document_user_access RENAME INDEX idx_sp_access_user TO IDX_F2A7EBFA76ED395
ALTER TABLE sharepoint_drive_selection CHANGE drive_id drive_id VARCHAR(255) NOT NULL, CHANGE root_item_id root_item_id VARCHAR(255) DEFAULT NULL
ALTER TABLE sharepoint_drive_selection RENAME INDEX idx_sp_drive_workspace TO IDX_D940C3BC82D40A1F
ALTER TABLE sharepoint_import_job CHANGE item_id item_id VARCHAR(255) NOT NULL, CHANGE idempotency_key idempotency_key VARCHAR(128) NOT NULL
ALTER TABLE sharepoint_import_job RENAME INDEX fk_sp_import_actor TO IDX_8EA6DA810DAF24A
ALTER TABLE sharepoint_import_job RENAME INDEX fk_sp_import_binding TO IDX_8EA6DA84AC8159D
ALTER TABLE sharepoint_import_job RENAME INDEX fk_sp_import_provenance TO IDX_8EA6DA8C24AFBDB
ALTER TABLE sharepoint_import_job RENAME INDEX fk_sp_import_unit TO IDX_8EA6DA89CB626FC
ALTER TABLE sharepoint_site_connection CHANGE site_id site_id VARCHAR(255) NOT NULL, CHANGE version version INT NOT NULL
ALTER TABLE sharepoint_site_connection RENAME INDEX idx_sp_site_connection TO IDX_9F0F60F43781B8F5
ALTER TABLE sharepoint_source_scope RENAME INDEX idx_sp_source_connection TO IDX_5D4070D93781B8F5
ALTER TABLE sharepoint_source_scope RENAME INDEX idx_sp_source_workspace TO IDX_5D4070D982D40A1F
ALTER TABLE sharepoint_write_confirmation CHANGE payload_hash payload_hash VARCHAR(64) NOT NULL, CHANGE token_hash token_hash VARCHAR(64) NOT NULL
ALTER TABLE sharepoint_write_confirmation RENAME INDEX fk_sp_write_confirm_actor TO IDX_FC1EDB2F10DAF24A
ALTER TABLE sharepoint_write_confirmation RENAME INDEX fk_sp_write_confirm_binding TO IDX_FC1EDB2F4AC8159D
ALTER TABLE sharepoint_write_operation CHANGE parent_item_id parent_item_id VARCHAR(255) NOT NULL, CHANGE source_hash source_hash VARCHAR(64) DEFAULT NULL, CHANGE idempotency_key idempotency_key VARCHAR(128) NOT NULL, CHANGE result_item_id result_item_id VARCHAR(255) DEFAULT NULL
ALTER TABLE sharepoint_write_operation RENAME INDEX fk_sp_write_actor TO IDX_EF4002AF10DAF24A
ALTER TABLE sharepoint_write_operation RENAME INDEX fk_sp_write_binding TO IDX_EF4002AF4AC8159D
ALTER TABLE sharepoint_write_operation RENAME INDEX fk_sp_write_unit TO IDX_EF4002AFB162C865
ALTER TABLE user CHANGE account_origin account_origin VARCHAR(255) DEFAULT 'local' NOT NULL
ALTER TABLE visual_studio_project CHANGE schema_version schema_version INT NOT NULL, CHANGE status status VARCHAR(32) NOT NULL, CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL, CHANGE work_folder_id work_folder_id BINARY(16) DEFAULT NULL
ALTER TABLE visual_studio_project RENAME INDEX fk_visual_studio_project_user TO IDX_2E218C1BA76ED395
ALTER TABLE visual_studio_project RENAME INDEX idx_visual_studio_project_deleted_by TO IDX_2E218C1BFCF2A97A
ALTER TABLE visual_studio_project RENAME INDEX idx_visual_studio_work_folder TO IDX_2E218C1B74241117
ALTER TABLE voice CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL
ALTER TABLE voice RENAME INDEX idx_voice_deleted_by TO IDX_E7FB583BFCF2A97A
ALTER TABLE watch CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE owner_user_id owner_user_id BINARY(16) DEFAULT NULL, CHANGE next_run_at next_run_at DATETIME DEFAULT NULL, CHANGE last_run_at last_run_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL, CHANGE archived_at archived_at DATETIME DEFAULT NULL, CHANGE next_digest_at next_digest_at DATETIME DEFAULT NULL, CHANGE legacy_web_monitor_id legacy_web_monitor_id BINARY(16) DEFAULT NULL
ALTER TABLE watch_alert CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE signal_id signal_id BINARY(16) NOT NULL, CHANGE dedup_until dedup_until DATETIME NOT NULL, CHANGE delivered_at delivered_at DATETIME DEFAULT NULL, CHANGE acknowledged_at acknowledged_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE watch_digest CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE window_start window_start DATETIME NOT NULL, CHANGE window_end window_end DATETIME NOT NULL, CHANGE scheduled_at scheduled_at DATETIME NOT NULL, CHANGE delivered_at delivered_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE watch_document CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE run_id run_id BINARY(16) NOT NULL, CHANGE source_id source_id BINARY(16) DEFAULT NULL, CHANGE evidence_deleted_at evidence_deleted_at DATETIME DEFAULT NULL, CHANGE published_at published_at DATETIME DEFAULT NULL, CHANGE collected_at collected_at DATETIME NOT NULL, CHANGE raw_expires_at raw_expires_at DATETIME NOT NULL, CHANGE metadata_expires_at metadata_expires_at DATETIME NOT NULL
ALTER TABLE watch_feedback CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE signal_id signal_id BINARY(16) NOT NULL, CHANGE alert_id alert_id BINARY(16) DEFAULT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE watch_read_state CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE last_read_at last_read_at DATETIME NOT NULL
ALTER TABLE watch_run CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE started_at started_at DATETIME DEFAULT NULL, CHANGE completed_at completed_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE pipeline_artifacts_deleted_at pipeline_artifacts_deleted_at DATETIME DEFAULT NULL, CHANGE follow_ups follow_ups JSON DEFAULT NULL, CHANGE quota_period_start quota_period_start DATETIME NOT NULL, CHANGE provider_credits_reserved provider_credits_reserved NUMERIC(23, 11) NOT NULL, CHANGE provider_credits_committed provider_credits_committed NUMERIC(23, 11) NOT NULL, CHANGE quota_status quota_status VARCHAR(16) NOT NULL, CHANGE quota_expires_at quota_expires_at DATETIME DEFAULT NULL, CHANGE quota_settled_at quota_settled_at DATETIME DEFAULT NULL
ALTER TABLE watch_signal CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE run_id run_id BINARY(16) NOT NULL, CHANGE reviewed_at reviewed_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE source_domains source_domains JSON DEFAULT NULL, CHANGE published_at published_at DATETIME DEFAULT NULL, CHANGE article article JSON DEFAULT NULL, CHANGE source_urls source_urls JSON DEFAULT NULL
ALTER TABLE watch_source CHANGE id id BINARY(16) NOT NULL, CHANGE watch_id watch_id BINARY(16) NOT NULL, CHANGE last_fetched_at last_fetched_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL
ALTER TABLE watch_worker_heartbeat CHANGE id id BINARY(16) NOT NULL, CHANGE last_seen_at last_seen_at DATETIME NOT NULL
ALTER TABLE web_ingestion_job CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE sync_lease_expires_at sync_lease_expires_at DATETIME DEFAULT NULL
ALTER TABLE web_ingestion_job RENAME INDEX fk_web_ingestion_job_user TO IDX_E49F80D3A76ED395
ALTER TABLE web_monitor CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) DEFAULT NULL, CHANGE last_checked_at last_checked_at DATETIME DEFAULT NULL, CHANGE next_check_at next_check_at DATETIME NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL
ALTER TABLE work_folder CHANGE deleted_at deleted_at DATETIME DEFAULT NULL, CHANGE deleted_by_user_id deleted_by_user_id BINARY(16) DEFAULT NULL, CHANGE purge_at purge_at DATETIME DEFAULT NULL
ALTER TABLE work_folder RENAME INDEX idx_work_folder_deleted_by TO IDX_475BCFEFFCF2A97A
ALTER TABLE work_folder_closure DROP FOREIGN KEY FK_FOLDER_CLOSURE_ANCESTOR
ALTER TABLE work_folder_closure DROP FOREIGN KEY FK_FOLDER_CLOSURE_DESCENDANT
ALTER TABLE work_folder_closure DROP FOREIGN KEY FK_FOLDER_CLOSURE_WORKSPACE
ALTER TABLE work_folder_context_block CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE source_updated_at source_updated_at DATETIME DEFAULT NULL, CHANGE indexed_at indexed_at DATETIME NOT NULL
ALTER TABLE work_folder_item CHANGE is_done is_done TINYINT(1) NOT NULL
ALTER TABLE work_folder_link CHANGE share_mode share_mode VARCHAR(24) NOT NULL
ALTER TABLE work_folder_link RENAME INDEX idx_work_folder_link_task TO IDX_30F25F278DB60186
ALTER TABLE workspace_membership RENAME INDEX idx_workspace_membership_connection TO IDX_6F485B8A3781B8F5
ALTER TABLE workspace_membership RENAME INDEX idx_workspace_membership_user TO IDX_6F485B8AA76ED395
DROP INDEX IDX_ASSISTANT_PURGE_AT ON assistant
DROP INDEX IDX_CLIENT_PRESENTATION_PURGE_AT ON client_presentation
DROP INDEX IDX_DATA_UNIT_PURGE_AT ON data_unit
DROP INDEX IDX_LIBRARY_ITEM_PURGE_AT ON library_item
DROP INDEX IDX_MS_CAPABILITY_TENANT ON microsoft_capability_control
DROP INDEX IDX_OAUTH_EXPECTED_WORKSPACE ON oauth_transaction
DROP INDEX IDX_PRESET_PURGE_AT ON preset
DROP INDEX IDX_RAG_OPERATION_DUE ON rag_remote_operation
DROP INDEX IDX_SP_IMPORT_RETRY ON sharepoint_import_job
DROP INDEX IDX_SP_IMPORT_STATE ON sharepoint_import_job
DROP INDEX IDX_SP_WRITE_CONFIRM_SCOPE ON sharepoint_write_confirmation
DROP INDEX IDX_SP_WRITE_STATE ON sharepoint_write_operation
DROP INDEX IDX_VISUAL_STUDIO_PROJECT_PURGE_AT ON visual_studio_project
DROP INDEX IDX_VOICE_PURGE_AT ON voice
DROP INDEX IDX_WEB_INGESTION_JOB_SYNC_LEASE ON web_ingestion_job
DROP INDEX IDX_WORK_FOLDER_PURGE_AT ON work_folder
DROP INDEX UNIQ_WEB_INGESTION_JOB_RESERVATION ON web_ingestion_job
DROP TABLE access_migration_issue
DROP TABLE agent_work_dependency
DROP TABLE agent_work_event
DROP TABLE agent_work_record
DROP TABLE assistant_skill
DROP TABLE assistant_skill_data_unit
DROP TABLE canvas_documents
DROP TABLE conversation_generation_run
DROP TABLE credit_reservation
DROP TABLE microsoft_identity_migration_issue
DROP TABLE notification
DROP TABLE privacy_erasure_asset
DROP TABLE privacy_erasure_outbox
DROP TABLE privacy_erasure_request
DROP TABLE privacy_legal_hold
DROP TABLE security_audit_head
DROP TABLE security_audit_log
DROP TABLE security_rate_limit
DROP TABLE work_folder_closure
