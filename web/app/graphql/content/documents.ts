import { gql } from '@apollo/client/core'

// GraphQL-документы контент-фабрики (configs/content/api/graphql/content.graphql).
// Мутации возвращают публикацию целиком (PUB_FIELDS), чтобы карточка обновлялась без перезагрузки.

const PUB_FIELDS = `id project_id parent_id title kind rubric sphere status priority planned_date planned_time body hashtags link assignee comment audience_id pain_ids placement_state placements { id platform_id status published_at url comment }`

export const CM_PROJECTS = gql`query CmProjects { contentProjects { id name description topic audience tone keywords competitors manager color } }`
export const CM_PLATFORMS = gql`query CmPlatforms { contentPlatforms { id project_id name kind url audience formats max_length per_week api_status } }`
export const CM_PUBLICATIONS = gql`query CmPublications { contentPublications(limit: 5000) { ${PUB_FIELDS} } }`
export const CM_MATERIALS = gql`query CmMaterials { contentMaterials { id project_id kind entry_date state sphere topic title body tags pains } }`
export const CM_EVENTS = gql`query CmEvents { contentEvents { id kind title event_date event_time comment } }`
export const CM_MY_ROLE = gql`query CmMyRole { contentMyRole }`
export const CM_REVIEW = gql`query CmReview($project_id: Int, $today: String) { contentReview(project_id: $project_id, today: $today) { code severity publication_id meta } }`
export const CM_IDEAS = gql`query CmIdeas($project_id: Int!, $count: Int, $locale: String) { contentIdeas(project_id: $project_id, count: $count, locale: $locale) { title kind rubric body hashtags planned_date planned_time platform_ids } }`
export const CM_PLAN_PROPOSAL = gql`query CmPlanProposal($project_id: Int!, $days: Int, $locale: String, $today: String) { contentPlanProposal(project_id: $project_id, days: $days, locale: $locale, today: $today) { title kind rubric body hashtags planned_date planned_time platform_ids } }`
export const CM_ADAPTATION = gql`query CmAdaptation($publication_id: ID!, $platform_id: Int!, $locale: String) { contentAdaptation(publication_id: $publication_id, platform_id: $platform_id, locale: $locale) { title kind rubric body hashtags planned_date planned_time platform_ids } }`
export const CM_MEMBERS = gql`query CmMembers { contentMembers { id user_id name email role } }`

export const CM_SAVE_PROJECT = gql`mutation CmSaveProject($id: ID, $input: ContentProjectInput!) { contentSaveProject(id: $id, input: $input) { id } }`
export const CM_DELETE_PROJECT = gql`mutation CmDeleteProject($id: ID!) { contentDeleteProject(id: $id) }`
export const CM_SAVE_PLATFORM = gql`mutation CmSavePlatform($id: ID, $input: ContentPlatformInput!) { contentSavePlatform(id: $id, input: $input) { id } }`
export const CM_DELETE_PLATFORM = gql`mutation CmDeletePlatform($id: ID!) { contentDeletePlatform(id: $id) }`
export const CM_SAVE_PUBLICATION = gql`mutation CmSavePublication($id: ID, $input: ContentPublicationInput!) { contentSavePublication(id: $id, input: $input) { ${PUB_FIELDS} } }`
export const CM_DELETE_PUBLICATION = gql`mutation CmDeletePublication($id: ID!) { contentDeletePublication(id: $id) }`
export const CM_MOVE_PUBLICATION = gql`mutation CmMovePublication($id: ID!, $status: String, $planned_date: String) { contentMovePublication(id: $id, status: $status, planned_date: $planned_date) { id } }`
export const CM_SET_PLACEMENT = gql`mutation CmSetPlacement($publication_id: ID!, $platform_id: Int!, $status: String!, $url: String, $comment: String) { contentSetPlacement(publication_id: $publication_id, platform_id: $platform_id, status: $status, url: $url, comment: $comment) { ${PUB_FIELDS} } }`
export const CM_DUPLICATE_PUBLICATION = gql`mutation CmDuplicatePublication($id: ID!) { contentDuplicatePublication(id: $id) { ${PUB_FIELDS} } }`
export const CM_SAVE_MATERIAL = gql`mutation CmSaveMaterial($id: ID, $input: ContentMaterialInput!) { contentSaveMaterial(id: $id, input: $input) { id } }`
export const CM_DELETE_MATERIAL = gql`mutation CmDeleteMaterial($id: ID!) { contentDeleteMaterial(id: $id) }`
export const CM_SAVE_EVENT = gql`mutation CmSaveEvent($id: ID, $input: ContentEventInput!) { contentSaveEvent(id: $id, input: $input) { id } }`
export const CM_DELETE_EVENT = gql`mutation CmDeleteEvent($id: ID!) { contentDeleteEvent(id: $id) }`
export const CM_SEED_DEMO = gql`mutation CmSeedDemo($locale: String) { contentSeedDemo(locale: $locale) }`
export const CM_SAVE_MEMBER = gql`mutation CmSaveMember($input: ContentMemberInput!) { contentSaveMember(input: $input) { id user_id name email role } }`
export const CM_REMOVE_MEMBER = gql`mutation CmRemoveMember($user_id: ID!) { contentRemoveMember(user_id: $user_id) }`
export const CM_USERS_SEARCH = gql`query CmUsersSearch($search: String) { adminUsers(search: $search, first: 10, page: 1) { data { id name email } } }`

export const CM_AI_STATUS = gql`query CmAiStatus { aiStatus { available source } }`
export const CM_AI_PROMPT = gql`mutation CmAiPrompt($input: ContentAiInput!) { contentAiPrompt(input: $input) }`
export const CM_AI_GENERATE = gql`mutation CmAiGenerate($input: ContentAiInput!) { contentAiGenerate(input: $input) { text items } }`

// Фаза 3: ИИ-идеи и план, обсуждение и согласование, пакетная адаптация.
const PROPOSAL_FIELDS = 'title kind rubric body hashtags planned_date planned_time platform_ids'
export const CM_AI_IDEAS = gql`mutation CmAiIdeas($project_id: Int!, $count: Int, $locale: String) { contentAiIdeas(project_id: $project_id, count: $count, locale: $locale) { ${PROPOSAL_FIELDS} } }`
export const CM_AI_PLAN = gql`mutation CmAiPlan($project_id: Int!, $days: Int, $today: String, $locale: String) { contentAiPlan(project_id: $project_id, days: $days, today: $today, locale: $locale) { ${PROPOSAL_FIELDS} } }`
export const CM_COMMENTS = gql`query CmComments($publication_id: ID!) { contentComments(publication_id: $publication_id) { id kind body author created_at } }`
export const CM_ADD_COMMENT = gql`mutation CmAddComment($publication_id: ID!, $body: String!) { contentAddComment(publication_id: $publication_id, body: $body) { id kind body author created_at } }`
export const CM_DECIDE = gql`mutation CmDecide($publication_id: ID!, $decision: ContentDecision!, $comment: String, $reason: String) { contentDecide(publication_id: $publication_id, decision: $decision, comment: $comment, reason: $reason) { id kind body author created_at } }`
const BATCH_FIELDS = 'batch_id total done skipped finished failed { platform_id error }'
export const CM_AI_ADAPT_ALL = gql`mutation CmAiAdaptAll($publication_id: ID!) { contentAiAdaptAll(publication_id: $publication_id) { ${BATCH_FIELDS} } }`
export const CM_BATCH = gql`query CmBatch($batch_id: String!) { contentBatch(batch_id: $batch_id) { ${BATCH_FIELDS} } }`

// Приём внешних материалов (docs/roadmap/CONTENT_PIPELINE.md, фаза 1): источники и «Входящие».
const SOURCE_FIELDS = 'id name channel trust mode active default_project_id expected_interval_min last_item_at key_prefix items_total items_today silent adapter url fetch_interval_min max_items_per_run adapter_config secret_ref secret_mode paused_reason next_run_at'
const ITEM_FIELDS = 'id source_id source_name external_id kind title excerpt language url origin_name origin_type collection_method published_at received_at state skip_reason is_test media_count tags forwarded_from'
export const CM_SOURCES = gql`query CmSources { contentSources { ${SOURCE_FIELDS} } }`
export const CM_ITEMS = gql`query CmItems($state: String, $source_id: Int, $is_test: Boolean, $search: String, $page: Int, $per_page: Int) { contentItems(state: $state, source_id: $source_id, is_test: $is_test, search: $search, page: $page, per_page: $per_page) { total data { ${ITEM_FIELDS} } } }`
export const CM_ITEM = gql`query CmItem($id: ID!) { contentItem(id: $id) { ${ITEM_FIELDS} body } }`
export const CM_INBOX_COUNTERS = gql`query CmInboxCounters { contentInboxCounters { received test sources_active sources_silent } }`
export const CM_CREATE_SOURCE = gql`mutation CmCreateSource($input: ContentSourceInput!) { contentCreateSource(input: $input) { key source { ${SOURCE_FIELDS} } } }`
export const CM_SAVE_SOURCE = gql`mutation CmSaveSource($id: ID!, $input: ContentSourceInput!) { contentSaveSource(id: $id, input: $input) { ${SOURCE_FIELDS} } }`
export const CM_SET_SOURCE_MODE = gql`mutation CmSetSourceMode($id: ID!, $mode: String!) { contentSetSourceMode(id: $id, mode: $mode) { ${SOURCE_FIELDS} } }`
export const CM_ROTATE_SOURCE_KEY = gql`mutation CmRotateSourceKey($id: ID!) { contentRotateSourceKey(id: $id) { key source { ${SOURCE_FIELDS} } } }`
export const CM_DELETE_SOURCE = gql`mutation CmDeleteSource($id: ID!) { contentDeleteSource(id: $id) }`
export const CM_ADD_MANUAL_ITEM = gql`mutation CmAddManualItem($input: ContentManualItemInput!) { contentAddManualItem(input: $input) { ${ITEM_FIELDS} } }`
export const CM_RETRACT_ITEM = gql`mutation CmRetractItem($id: ID!) { contentRetractItem(id: $id) { ${ITEM_FIELDS} } }`

// Узлы сбора, секреты и источники узлового канала (фаза 2).
const NODE_FIELDS = 'id name status enabled version concurrency adapters capabilities labels { key value } running key_prefix last_heartbeat_at fail_streak cpu_pct mem_mb local_secrets'
const SECRET_FIELDS = 'id name type last4 version note rotated_at used_by'
export const CM_NODES = gql`query CmNodes { contentNodes { ${NODE_FIELDS} } contentSecrets { ${SECRET_FIELDS} } contentCollectionSettings { identity { user_agent bot_page } politeness { domain_min_interval_s retries timeout_s robots_ttl_s } } }`
export const CM_CREATE_NODE = gql`mutation CmCreateNode($input: ContentNodeInput!) { contentCreateNode(input: $input) { code node { ${NODE_FIELDS} } } }`
export const CM_SAVE_NODE = gql`mutation CmSaveNode($id: ID!, $input: ContentNodeInput!) { contentSaveNode(id: $id, input: $input) { ${NODE_FIELDS} } }`
export const CM_REGENERATE_NODE_CODE = gql`mutation CmRegenerateNodeCode($id: ID!) { contentRegenerateNodeCode(id: $id) { code node { ${NODE_FIELDS} } } }`
export const CM_NODE_COMMAND = gql`mutation CmNodeCommand($id: ID!, $type: String!) { contentNodeCommand(id: $id, type: $type) { ${NODE_FIELDS} } }`
export const CM_REVOKE_NODE = gql`mutation CmRevokeNode($id: ID!) { contentRevokeNode(id: $id) { ${NODE_FIELDS} } }`
export const CM_DELETE_NODE = gql`mutation CmDeleteNode($id: ID!) { contentDeleteNode(id: $id) }`
export const CM_SAVE_SECRET = gql`mutation CmSaveSecret($input: ContentSecretInput!) { contentSaveSecret(input: $input) { ${SECRET_FIELDS} } }`
export const CM_DELETE_SECRET = gql`mutation CmDeleteSecret($id: ID!) { contentDeleteSecret(id: $id) }`
export const CM_SAVE_COLLECTION_SETTINGS = gql`mutation CmSaveCollectionSettings($input: ContentCollectionSettingsInput!) { contentSaveCollectionSettings(input: $input) { identity { user_agent bot_page } politeness { domain_min_interval_s retries timeout_s robots_ttl_s } } }`
export const CM_SECRET_NAMES = gql`query CmSecretNames { contentSecrets { id name } }`
export const CM_SAVE_NODE_SOURCE = gql`mutation CmSaveNodeSource($id: ID, $input: ContentNodeSourceInput!) { contentSaveNodeSource(id: $id, input: $input) { ${SOURCE_FIELDS} } }`
export const CM_RESUME_SOURCE = gql`mutation CmResumeSource($id: ID!) { contentResumeSource(id: $id) { ${SOURCE_FIELDS} } }`
export const CM_RUN_SOURCE_NOW = gql`mutation CmRunSourceNow($id: ID!) { contentRunSourceNow(id: $id) { ${SOURCE_FIELDS} } }`

// Обработка материалов: сюжеты и правила конвейера (фаза 3).
const STORY_FIELDS = 'id project_id project_name title summary category city score status dismiss_reason has_updates first_seen_at last_item_at snoozed_until items_count sources_count ai_task ai_error score_reason publication_id checks { code ok detail }'
const STORY_FACTS = 'facts { id item_id text quote verified included edited }'
const STORY_ITEMS = 'items { id source_name title excerpt url published_at received_at origin_name is_duplicate retracted }'
const RULES_FIELDS = 'project_id version min_chars stop_words stop_sources ad_filter cluster_window_h cluster_threshold include_words exclude_words auto_score history { version created_at reason is_current }'
export const CM_STORIES = gql`query CmStories($status: String, $project_id: Int, $search: String, $updated_only: Boolean, $page: Int, $per_page: Int) { contentStories(status: $status, project_id: $project_id, search: $search, updated_only: $updated_only, page: $page, per_page: $per_page) { total data { ${STORY_FIELDS} } } contentStoryCounters { inbox selected snoozed dismissed updated unrouted skipped } }`
export const CM_STORY = gql`query CmStory($id: ID!) { contentStory(id: $id) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_SET_STORY_STATUS = gql`mutation CmSetStoryStatus($id: ID!, $status: String!, $reason: String, $snoozed_until: String) { contentSetStoryStatus(id: $id, status: $status, reason: $reason, snoozed_until: $snoozed_until) { ${STORY_FIELDS} } }`
export const CM_MERGE_STORIES = gql`mutation CmMergeStories($into_id: ID!, $from_id: ID!) { contentMergeStories(into_id: $into_id, from_id: $from_id) { ${STORY_FIELDS} ${STORY_ITEMS} } }`
export const CM_SPLIT_STORY = gql`mutation CmSplitStory($story_id: ID!, $item_id: ID!) { contentSplitStory(story_id: $story_id, item_id: $item_id) { ${STORY_FIELDS} ${STORY_ITEMS} } }`
export const CM_RUN_STORY_AI = gql`mutation CmRunStoryAi($id: ID!, $step: String!, $locale: String) { contentRunStoryAi(id: $id, step: $step, locale: $locale) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_SCORE_STORY = gql`mutation CmScoreStory($id: ID!) { contentScoreStory(id: $id) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_EXTRACT_FACTS = gql`mutation CmExtractFacts($id: ID!) { contentExtractStoryFacts(id: $id) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_SAVE_FACTS = gql`mutation CmSaveFacts($story_id: ID!, $facts: [ContentStoryFactInput!]!) { contentSaveStoryFacts(story_id: $story_id, facts: $facts) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_DRAFT_STORY = gql`mutation CmDraftStory($id: ID!, $locale: String) { contentDraftStory(id: $id, locale: $locale) { ${STORY_FIELDS} ${STORY_FACTS} ${STORY_ITEMS} } }`
export const CM_REPROCESS_ITEMS = gql`mutation CmReprocessItems($state: String!) { contentReprocessItems(state: $state) }`
export const CM_PIPELINE_RULES = gql`query CmPipelineRules($project_id: Int) { contentPipelineRules(project_id: $project_id) { ${RULES_FIELDS} } contentStoryCounters { unrouted skipped } contentSources { id name channel } }`
export const CM_SAVE_PIPELINE_RULES = gql`mutation CmSavePipelineRules($project_id: Int, $input: ContentPipelineRulesInput!, $reason: String) { contentSavePipelineRules(project_id: $project_id, input: $input, reason: $reason) { ${RULES_FIELDS} } }`

// Telegram (MTProto): согласие владельца и вход в аккаунт командами узлу.
export const CM_TG_CONSENT = gql`query CmTgConsent { contentTelegramConsent }`
export const CM_TG_ACCEPT = gql`mutation CmTgAccept { contentAcceptTelegramConsent }`
export const CM_TG_LOGIN = gql`mutation CmTgLogin($id: ID!, $step: String!, $secret_name: String!, $api_id: String, $api_hash: String, $phone: String, $code: String, $password: String) { contentNodeTelegramLogin(id: $id, step: $step, secret_name: $secret_name, api_id: $api_id, api_hash: $api_hash, phone: $phone, code: $code, password: $password) { command_id status } }`
export const CM_TG_LOGIN_RESULT = gql`query CmTgLoginResult($command_id: ID!) { contentTelegramLoginResult(command_id: $command_id) { status result detail } }`

const REPORT_CHANNEL_FIELDS = 'id bot_id bot_username title project_id status minimal locale last_error linked_at expires_at'
export const CM_REPORT_STATE = gql`query CmReportState { contentReportBots { id name username } contentReportChannels { ${REPORT_CHANNEL_FIELDS} } }`
export const CM_REPORT_LINK = gql`mutation CmReportLink($bot_id: ID!, $project_id: ID, $minimal: Boolean, $locale: String) { contentReportLink(bot_id: $bot_id, project_id: $project_id, minimal: $minimal, locale: $locale) { code command channel { ${REPORT_CHANNEL_FIELDS} } } }`
export const CM_REPORT_SAVE = gql`mutation CmReportSave($id: ID!, $input: ContentReportChannelInput!) { contentReportChannelSave(id: $id, input: $input) { ${REPORT_CHANNEL_FIELDS} } }`
export const CM_REPORT_DELETE = gql`mutation CmReportDelete($id: ID!) { contentReportChannelDelete(id: $id) }`
export const CM_REPORT_TEST = gql`mutation CmReportTest($id: ID!) { contentReportTest(id: $id) { ${REPORT_CHANNEL_FIELDS} } }`

const POLICY_FIELDS = 'version kill platform_enabled profiles { key config } params { key group type value default min max options source } versions { version reason created_at }'
export const CM_POLICY = gql`query CmPolicy($p: ID) { contentPolicy(project_id: $p) { ${POLICY_FIELDS} } contentAutopublishReadiness(project_id: $p) { ready count window checks { key value target ok direction } } }`
export const CM_POLICY_SAVE = gql`mutation CmPolicySave($p: ID, $config: String!, $reason: String, $confirm: Boolean) { contentPolicySave(project_id: $p, config: $config, reason: $reason, confirm: $confirm) { ${POLICY_FIELDS} } }`
export const CM_POLICY_RESTORE = gql`mutation CmPolicyRestore($p: ID, $version: Int!) { contentPolicyRestore(project_id: $p, version: $version) { ${POLICY_FIELDS} } }`
export const CM_DECISIONS = gql`query CmDecisions($p: ID) { contentPublishDecisions(project_id: $p, limit: 100) { id publication_id title mode decision verdict reasons policy_version attempts human_action auto_state hold_until auto_reason created_at } }`

const DEST_FIELDS = 'id project_id name type mode allow_auto_publish active url method body body_format ref_path retract_url retract_method retract_body locale category ai_label_text header_names'
const DELIVERY_FIELDS = 'id destination_id destination_name mode status external_ref error attempts sent_at published_at retracted_at retract_reason'
export const CM_DESTINATIONS = gql`query CmDestinations { contentDestinations { ${DEST_FIELDS} } }`
export const CM_SAVE_DESTINATION = gql`mutation CmSaveDestination($id: ID, $input: ContentDestinationInput!) { contentSaveDestination(id: $id, input: $input) { ${DEST_FIELDS} } }`
export const CM_DELETE_DESTINATION = gql`mutation CmDeleteDestination($id: ID!) { contentDeleteDestination(id: $id) }`
export const CM_DELIVERIES = gql`query CmDeliveries($publication_id: ID!) { contentDeliveries(publication_id: $publication_id) { ${DELIVERY_FIELDS} } contentDestinations { id name type mode active project_id } }`
export const CM_DELIVER = gql`mutation CmDeliver($publication_id: ID!, $destination_id: ID!, $mode: String) { contentDeliver(publication_id: $publication_id, destination_id: $destination_id, mode: $mode) { ${DELIVERY_FIELDS} } }`
export const CM_RETRACT_DELIVERY = gql`mutation CmRetractDelivery($id: ID!) { contentRetractDelivery(id: $id) { ${DELIVERY_FIELDS} } }`
export const CM_DELIVERY_PREVIEW = gql`query CmDeliveryPreview($publication_id: ID!, $destination_id: ID!, $mode: String) { contentDeliveryPreview(publication_id: $publication_id, destination_id: $destination_id, mode: $mode) { url method body } }`

export const CM_POLICY_SIMULATE = gql`query CmPolicySimulate($p: ID, $config: String!) { contentPolicySimulate(project_id: $p, config: $config, limit: 100) { total skipped would_publish would_human changed human_total agree_old agree_new reasons { code count } changes { id title from to } } }`
export const CM_AUTOPUBLISH_KILL = gql`mutation CmAutopublishKill($on: Boolean!) { contentAutopublishKill(on: $on) }`
export const CM_CANCEL_AUTO = gql`mutation CmCancelAuto($id: ID!) { contentCancelAutoPublish(decision_id: $id) { id auto_state auto_reason } }`
