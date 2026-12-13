<?php

namespace data;

class SysObjects {
    //-------------------------------------------------------------------------------
    //system objects: declaration needed here to use management infrastructure only; not user selectable or else
    public static function get() {
	return [
	    //fields: base (Field) and sub-classes
	    'Field' => [
		'class' => 'sys\fields\Field',
	    ],
	    'Field_text' => [
		'class' => 'sys\fields\Field_text',
		'field' => true
	    ],
	    'Field_textarea' => [
		'class' => 'sys\fields\Field_textarea',
		'field' => true
	    ],
	    'Field_number' => [
		'class' => 'sys\fields\Field_number',
		'field' => true
	    ],
	    'Field_email' => [
		'class' => 'sys\fields\Field_email',
		'field' => true
	    ],
	    'Field_url' => [
		'class' => 'sys\fields\Field_url',
		'field' => true
	    ],
	    'Field_checkbox' => [
		'class' => 'sys\fields\Field_checkbox',
		'field' => true
	    ],
	    'Field_switch' => [
		'class' => 'sys\fields\Field_switch',
		'field' => true
	    ],
	    'Field_datetime' => [
		'class' => 'sys\fields\Field_datetime',
		'field' => true
	    ],
	    'Field_date' => [
		'class' => 'sys\fields\Field_date',
		'field' => true
	    ],
	    'Field_select' => [
		'class' => 'sys\fields\Field_select',
		'field' => true
	    ],
	    'Field_object' => [
		'class' => 'sys\fields\Field_object',
		'field' => true
	    ],


	    'Account' => [
		'class' => 'models\Account',
	    ],
	    //CLD: 2026-11-27T10:00:00+02:00: the entries of a project's Files: files (the default variant: the documents without __variant) and folders
	    'FileEntry' => [
		'class' => 'models\FileEntry',
		'has-variants' => true,
	    ],
	    'File' => [
		'class' => 'models\File',
		'variant-of' => 'FileEntry',
		'default-variant' => true,
		'userSelectable' => true,
	    ],
	    'Folder' => [
		'class' => 'models\Folder',
		'variant-of' => 'FileEntry',
	    ],
	    'User' => [
		'class' => 'models\User',
		'userSelectable' => true,
	    ],
	    'ProjectInvite' => [
		'class' => 'models\user\ProjectInvite',
		'auditLog' => false,
	    ],
	    //the sign-in throttle (failed attempts and locks; SiteController login / tfa)
	    'LoginThrottle' => [
		'class' => 'models\user\LoginThrottle',
		'auditLog' => false,
	    ],
	    //the web sessions' records (sys\Session)
	    'WebSession' => [
		'class' => 'models\sys\WebSession',
		'auditLog' => false,
	    ],


	    'ObjectDef' => [
		'class' => 'sys\ObjectDef',
	    ],
	    'Role' => [
		'class' => 'models\Role',
	    ],
	    'Project' => [
		'class' => 'models\Project',
	    ],
	    'Workflow' => [
		'class' => 'models\Workflow',
	    ],
	    'WfNode' => [
		'class' => 'models\wf\WfNode',
	    ],
	    'WfEdge' => [
		'class' => 'models\wf\WfEdge',
	    ],
	    'WfExecution' => [
		'class' => 'models\wf\WfExecution',
		'auditLog' => false,
	    ],
	    //CLD: 2026-12-12T12:00:00Z: an execution's variables, a record each; its log, a record per line
	    'WfExecutionValue' => [
		'class' => 'models\wf\WfExecutionValue',
		'auditLog' => false,
	    ],
	    'WfExecutionMessage' => [
		'class' => 'models\wf\WfExecutionMessage',
		'auditLog' => false,
	    ],
	    //published versions of workflows
	    'WfVersion' => [
		'class' => 'models\wf\WfVersion',
		'auditLog' => false,
	    ],
	    'AuditLog' => [
		'class' => 'models\AuditLog',
		'auditLog' => false,
	    ],
	    //the audit log's seal per account (AuditLog::nextSeq, prune, verify)
	    'AuditSeal' => [
		'class' => 'models\AuditSeal',
		'auditLog' => false,
	    ],
	    //the execution log (never recorded in either log)
	    'ExecutionLog' => [
		'class' => 'models\ExecutionLog',
		'auditLog' => false,
	    ],
	    'Job' => [
		'class' => 'models\Job',
		'auditLog' => false,
	    ],
	    //Signup is registered by the Registration plugin
	    'DataTableDef' => [
		'class' => 'models\datatable\DataTableDef',
	    ],
	    //the saved views of a data table (named filters)
	    'DataTableView' => [
		'class' => 'models\datatable\DataTableView',
	    ],
	    //the knowledge bases (documents cut into chunks, searched by meaning and by words: the Knowledge base step, the AI steps' tool); their documents and
	    //chunks are written in bulk, not in the audit log
	    'KnowledgeBase' => [
		'class' => 'models\kb\KnowledgeBase',
	    ],
	    'KbDocument' => [
		'class' => 'models\kb\KbDocument',
		'auditLog' => false,
	    ],
	    'KbChunk' => [
		'class' => 'models\kb\KbChunk',
		'auditLog' => false,
	    ],
	    //the account's embedding model (the knowledge bases': Settings, Knowledge bases)
	    'EmbeddingSettings' => [
		'class' => 'models\kb\EmbeddingSettings',
	    ],
	    //the project's MCP server (controllers\McpController)
	    'McpToken' => [
		'class' => 'models\mcp\McpToken',
	    ],

	    'Credential' => [
		'class' => 'models\Credential',
		'has-variants' => true,
	    ],
	    'CredentialApiKey' => [
		'class' => 'models\credential\CredentialApiKey',
		'variant-of' => 'Credential',
	    ],
	    'CredentialBasicAuth' => [
		'class' => 'models\credential\CredentialBasicAuth',
		'variant-of' => 'Credential',
	    ],
	    'CredentialBearer' => [
		'class' => 'models\credential\CredentialBearer',
		'variant-of' => 'Credential',
	    ],
	    'CredentialOpenAI' => [
		'class' => 'models\credential\CredentialOpenAI',
		'variant-of' => 'Credential',
	    ],
	    //a Lemonade server (OpenAI-compatible; the Lemonade AI step) and an Ollama server (the Ollama step)
	    'CredentialLemonade' => [
		'class' => 'models\credential\CredentialLemonade',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T23:55:00+02:00: Mistral AI's API (the Mistral step, the Assistant, embeddings)
	    'CredentialMistral' => [
		'class' => 'models\credential\CredentialMistral',
		'variant-of' => 'Credential',
	    ],
	    'CredentialLmStudio' => [
		'class' => 'models\credential\CredentialLmStudio',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-15T21:47:55+02:00: a vLLM server (OpenAI-compatible; the vLLM step)
	    'CredentialVllm' => [
		'class' => 'models\credential\CredentialVllm',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-15T21:50:13+02:00: a LiteLLM proxy (OpenAI-compatible; the LiteLLM step)
	    'CredentialLiteLlm' => [
		'class' => 'models\credential\CredentialLiteLlm',
		'variant-of' => 'Credential',
	    ],
	    'CredentialOllama' => [
		'class' => 'models\credential\CredentialOllama',
		'variant-of' => 'Credential',
	    ],
	    'CredentialAnthropic' => [
		'class' => 'models\credential\CredentialAnthropic',
		'variant-of' => 'Credential',
	    ],
	    //the Google Gemini API (the Gemini step)
	    'CredentialGemini' => [
		'class' => 'models\credential\CredentialGemini',
		'variant-of' => 'Credential',
	    ],
	    //an MCP server whose tools the AI steps can use (util\mcp\Client)
	    'CredentialMcp' => [
		'class' => 'models\credential\CredentialMcp',
		'variant-of' => 'Credential',
	    ],
	    'CredentialImap' => [
		'class' => 'models\credential\CredentialImap',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-28T18:00:00+02:00: an SMTP server (host, port, security, optional username / password), for Send email (SMTP)
	    'CredentialSmtp' => [
		'class' => 'models\credential\CredentialSmtp',
		'variant-of' => 'Credential',
	    ],
	    //the Google credentials (OAuth: Mail, Drive, Sheets, Calendar, Docs), core for every account
	    'CredentialGoogleMail' => [
		'class' => 'models\credential\CredentialGoogleMail',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleDrive' => [
		'class' => 'models\credential\CredentialGoogleDrive',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleSheets' => [
		'class' => 'models\credential\CredentialGoogleSheets',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleCalendar' => [
		'class' => 'models\credential\CredentialGoogleCalendar',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleDocs' => [
		'class' => 'models\credential\CredentialGoogleDocs',
		'variant-of' => 'Credential',
	    ],
	    //the Microsoft credentials (Microsoft 365 Mail over IMAP, and the Microsoft Graph ones: Outlook Mail, Outlook Calendar, OneDrive & SharePoint, Teams), core for every
	    //account
	    'CredentialMicrosoftMail' => [
		'class' => 'models\credential\CredentialMicrosoftMail',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftOutlook' => [
		'class' => 'models\credential\CredentialMicrosoftOutlook',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftCalendar' => [
		'class' => 'models\credential\CredentialMicrosoftCalendar',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftFiles' => [
		'class' => 'models\credential\CredentialMicrosoftFiles',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftTeams' => [
		'class' => 'models\credential\CredentialMicrosoftTeams',
		'variant-of' => 'Credential',
	    ],
	    //an FTP / FTPS / SFTP server and a key to decrypt files with (the FTP / SFTP step)
	    'CredentialFtp' => [
		'class' => 'models\credential\CredentialFtp',
		'variant-of' => 'Credential',
	    ],
	    //the databases (the Database step), core for every account; each offered when PHP
	    //has its PDO driver (Credential::available())
	    'CredentialMysql' => [
		'class' => 'models\credential\CredentialMysql',
		'variant-of' => 'Credential',
	    ],
	    'CredentialPostgres' => [
		'class' => 'models\credential\CredentialPostgres',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMssql' => [
		'class' => 'models\credential\CredentialMssql',
		'variant-of' => 'Credential',
	    ],
	    'CredentialOracle' => [
		'class' => 'models\credential\CredentialOracle',
		'variant-of' => 'Credential',
	    ],
	    'CredentialFirebird' => [
		'class' => 'models\credential\CredentialFirebird',
		'variant-of' => 'Credential',
	    ],
	    'CredentialOdbc' => [
		'class' => 'models\credential\CredentialOdbc',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T10:00:00+02:00: a Shopify store's Admin API access (the Shopify steps and event trigger), core for every account
	    //CLD: 2026-11-12T18:00:00+02:00: a Salesforce org's API access (the Salesforce steps and record trigger), core for every account
	    'CredentialSalesforce' => [
		'class' => 'models\credential\CredentialSalesforce',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T16:00:00+02:00: a HubSpot account's API access (the HubSpot steps and record trigger), core for every account
	    'CredentialHubSpot' => [
		'class' => 'models\credential\CredentialHubSpot',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T23:30:00+02:00: a Yousign organization's API key (the Yousign steps and event trigger), core for every account
	    'CredentialYousign' => [
		'class' => 'models\credential\CredentialYousign',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-13T00:30:00+02:00: an Infobip account (the Infobip steps), core for every account
	    'CredentialInfobip' => [
		'class' => 'models\credential\CredentialInfobip',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-15T16:00:00+02:00: the email services (the Brevo, Mailjet and Amazon SES steps), core for every account
	    'CredentialBrevo' => [
		'class' => 'models\credential\CredentialBrevo',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMailjet' => [
		'class' => 'models\credential\CredentialMailjet',
		'variant-of' => 'Credential',
	    ],
	    'CredentialAmazonSes' => [
		'class' => 'models\credential\CredentialAmazonSes',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-26T02:00:00+02:00: an Okta org (the Okta steps and event trigger), core for every account
	    'CredentialOkta' => [
		'class' => 'models\credential\CredentialOkta',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-26T01:00:00+02:00: a Microsoft Entra ID tenant's app (the Entra ID steps and change trigger), core for every account
	    'CredentialEntra' => [
		'class' => 'models\credential\CredentialEntra',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-26T00:00:00+02:00: a GitLab account, gitlab.com or self-managed (the GitLab steps and event trigger), core for every account
	    'CredentialGitLab' => [
		'class' => 'models\credential\CredentialGitLab',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-25T21:00:00+02:00: a GitHub account, github.com or Enterprise Server (the GitHub steps and event trigger), core for every account
	    'CredentialGitHub' => [
		'class' => 'models\credential\CredentialGitHub',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-25T18:00:00+02:00: an S3 storage account, Amazon S3 or S3-compatible (the S3 steps and object trigger), core for every account
	    'CredentialS3' => [
		'class' => 'models\credential\CredentialS3',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-25T14:00:00+02:00: a Slack workspace's app (the Slack steps and message trigger), core for every account
	    'CredentialSlack' => [
		'class' => 'models\credential\CredentialSlack',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T23:45:00+02:00: a Zendesk Support account (the Zendesk steps and ticket trigger), core for every account
	    'CredentialZendesk' => [
		'class' => 'models\credential\CredentialZendesk',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T14:00:00+02:00: a Jira site (the Jira steps and issue trigger), core for every account
	    'CredentialJira' => [
		'class' => 'models\credential\CredentialJira',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-12T12:00:00+02:00: a Nextcloud user's access (the Nextcloud steps and file trigger), core for every account
	    'CredentialNextcloud' => [
		'class' => 'models\credential\CredentialNextcloud',
		'variant-of' => 'Credential',
	    ],
	    'CredentialShopify' => [
		'class' => 'models\credential\CredentialShopify',
		'variant-of' => 'Credential',
	    ],
	    //CLD: 2026-11-21T21:00:00+02:00: servers the SSH and Windows steps run commands on, core for every account
	    'CredentialSsh' => [
		'class' => 'models\credential\CredentialSsh',
		'variant-of' => 'Credential',
	    ],
	    'CredentialWindows' => [
		'class' => 'models\credential\CredentialWindows',
		'variant-of' => 'Credential',
	    ],
	    //an LDAP server (the LDAP step), core for every account
	    'CredentialLdap' => [
		'class' => 'models\credential\CredentialLdap',
		'variant-of' => 'Credential',
	    ],
	    'CredentialDecryption' => [
		'class' => 'models\credential\CredentialDecryption',
		'variant-of' => 'Credential',
	    ],
	    //a key to encrypt files with before sending them (the FTP / SFTP Upload step)
	    'CredentialEncryption' => [
		'class' => 'models\credential\CredentialEncryption',
		'variant-of' => 'Credential',
	    ],
	    //your private key to sign files with before sending them (the FTP / SFTP Upload step)
	    'CredentialSigning' => [
		'class' => 'models\credential\CredentialSigning',
		'variant-of' => 'Credential',
	    ],
	    //what the senders sign with, to check the signatures of files downloaded (the FTP / SFTP step)
	    'CredentialVerification' => [
		'class' => 'models\credential\CredentialVerification',
		'variant-of' => 'Credential',
	    ],
	    //a project variable, {{ vars.<name> }}
	    'CredentialVariable' => [
		'class' => 'models\credential\CredentialVariable',
		'variant-of' => 'Credential',
	    ],




	    //CLD: 2026-12-13T12:00:00+02:00: the workflow steps (models\node); the order is the step picker's. 'wfNode': the step's fqname, its class's $type::$name;
	    //'endpoint': a vendor trigger's address /trigger/<endpoint>/<token>. WfNode::nodeClasses and endpoints read them without loading the classes;
	    //'channel': the conversations a chat trigger starts (AgentConversation.channel), answered by its class's reply() (util\agent\Channels::deliver)
	    'NodeCoreIf' => [
		'class' => 'models\node\NodeCoreIf',
		'wfNode' => 'core::if',
	    ],
	    'NodeCoreSwitch' => [
		'class' => 'models\node\NodeCoreSwitch',
		'wfNode' => 'core::switch',
	    ],
	    'NodeCoreMerge' => [
		'class' => 'models\node\NodeCoreMerge',
		'wfNode' => 'core::merge',
	    ],
	    'NodeCoreNote' => [
		'class' => 'models\node\NodeCoreNote',
		'wfNode' => 'core::note',
	    ],
	    'NodeCoreLoop' => [
		'class' => 'models\node\NodeCoreLoop',
		'wfNode' => 'core::loop',
	    ],
	    'NodeTriggerManual' => [
		'class' => 'models\node\NodeTriggerManual',
		'wfNode' => 'trigger::manual',
	    ],
	    'NodeTriggerWebhook' => [
		'class' => 'models\node\NodeTriggerWebhook',
		'wfNode' => 'trigger::webhook',
	    ],
	    //Email (inbound): available() when Haraka is found
	    'NodeTriggerEmail' => [
		'class' => 'models\node\NodeTriggerEmail',
		'wfNode' => 'trigger::email',
	    ],
	    //File upload trigger
	    'NodeTriggerFile' => [
		'class' => 'models\node\NodeTriggerFile',
		'wfNode' => 'trigger::file',
	    ],
	    'NodeTriggerSchedule' => [
		'class' => 'models\node\NodeTriggerSchedule',
		'wfNode' => 'trigger::schedule',
	    ],
	    //Called by a workflow (the workflow is started by the Run a workflow step of another one: its inputs and outputs)
	    'NodeTriggerCall' => [
		'class' => 'models\node\NodeTriggerCall',
		'wfNode' => 'trigger::call',
	    ],
	    'NodeAppSet' => [
		'class' => 'models\node\NodeAppSet',
		'wfNode' => 'app::set',
	    ],
	    'NodeAppCode' => [
		'class' => 'models\node\NodeAppCode',
		'wfNode' => 'app::code',
	    ],
	    'NodeAppHttp' => [
		'class' => 'models\node\NodeAppHttp',
		'wfNode' => 'app::http',
	    ],
	    'NodeAppDownload' => [
		'class' => 'models\node\NodeAppDownload',
		'wfNode' => 'app::download',
	    ],
	    //CLD: 2026-12-04T12:00:00Z: Spreadsheet file (rows written to / read from an .xlsx or .csv file of the project's Files; no credential)
	    'NodeAppSpreadsheet' => [
		'class' => 'models\node\NodeAppSpreadsheet',
		'wfNode' => 'app::spreadsheet',
	    ],
	    //CLD: 2026-11-28T16:00:00+02:00: XML to JSON (an XML file or text as data, util\Xml; optionally a .json file in the project's Files)
	    'NodeAppXmlJson' => [
		'class' => 'models\node\NodeAppXmlJson',
		'wfNode' => 'app::xml-json',
	    ],
	    //CLD: 2026-11-22T12:00:00+02:00: PDF document (designed in the step, filled with the variables, made by tc-lib-pdf, saved in the project's Files; no credential)
	    'NodeAppPdf' => [
		'class' => 'models\node\NodeAppPdf',
		'wfNode' => 'app::pdf',
	    ],
	    //Read a web page (the basic HTTP Request: a GET, the page's text or HTML)
	    'NodeAppWebPage' => [
		'class' => 'models\node\NodeAppWebPage',
		'wfNode' => 'app::webpage',
	    ],
	    //Read a certificate (an SSL / TLS certificate decoded: the one a server sends, or a certificate file at a URL)
	    'NodeAppCertificate' => [
		'class' => 'models\node\NodeAppCertificate',
		'wfNode' => 'app::certificate',
	    ],
	    //FTP / SFTP (list or download files: filters, decryption, decompression, afterwards delete / move)
	    'NodeAppFtp' => [
		'class' => 'models\node\NodeAppFtp',
		'wfNode' => 'app::ftp',
	    ],
	    //FTP / SFTP Upload (project files or a text; compression, encryption, safe .part upload, if the file exists)
	    'NodeAppFtpUpload' => [
		'class' => 'models\node\NodeAppFtpUpload',
		'wfNode' => 'app::ftp-upload',
	    ],
	    //Database (query and change SQL databases), core for every account: one step per database type; each not in the palette when PHP has no PDO driver of its type
	    //(WfNode::available())
	    'NodeAppMysql' => [
		'class' => 'models\node\NodeAppMysql',
		'wfNode' => 'app::mysql',
	    ],
	    'NodeAppPostgres' => [
		'class' => 'models\node\NodeAppPostgres',
		'wfNode' => 'app::postgres',
	    ],
	    'NodeAppMssql' => [
		'class' => 'models\node\NodeAppMssql',
		'wfNode' => 'app::mssql',
	    ],
	    'NodeAppOracle' => [
		'class' => 'models\node\NodeAppOracle',
		'wfNode' => 'app::oracle',
	    ],
	    'NodeAppFirebird' => [
		'class' => 'models\node\NodeAppFirebird',
		'wfNode' => 'app::firebird',
	    ],
	    'NodeAppOdbc' => [
		'class' => 'models\node\NodeAppOdbc',
		'wfNode' => 'app::odbc',
	    ],
	    //CLD: 2026-11-12T10:00:00+02:00: Shopify (one step per area, NodeAppShopify their base; the event trigger: the store's webhooks), core for every account
	    'NodeAppShopOrders' => [
		'class' => 'models\node\NodeAppShopOrders',
		'wfNode' => 'app::shopify-orders',
	    ],
	    'NodeAppShopProducts' => [
		'class' => 'models\node\NodeAppShopProducts',
		'wfNode' => 'app::shopify-products',
	    ],
	    'NodeAppShopInventory' => [
		'class' => 'models\node\NodeAppShopInventory',
		'wfNode' => 'app::shopify-inventory',
	    ],
	    'NodeAppShopCustomers' => [
		'class' => 'models\node\NodeAppShopCustomers',
		'wfNode' => 'app::shopify-customers',
	    ],
	    'NodeAppShopStore' => [
		'class' => 'models\node\NodeAppShopStore',
		'wfNode' => 'app::shopify-store',
	    ],
	    'NodeAppShopGraphql' => [
		'class' => 'models\node\NodeAppShopGraphql',
		'wfNode' => 'app::shopify-graphql',
	    ],
	    'NodeTriggerShopify' => [
		'class' => 'models\node\NodeTriggerShopify',
		'wfNode' => 'trigger::shopify',
		'endpoint' => 'shopify',
	    ],
	    //CLD: 2026-11-12T18:00:00+02:00: Salesforce (one step per area, NodeAppSalesforce their base; the record trigger: a SOQL query on a schedule), core for every account
	    'NodeAppSfRecords' => [
		'class' => 'models\node\NodeAppSfRecords',
		'wfNode' => 'app::salesforce-records',
	    ],
	    'NodeAppSfOrg' => [
		'class' => 'models\node\NodeAppSfOrg',
		'wfNode' => 'app::salesforce-org',
	    ],
	    'NodeAppSfApi' => [
		'class' => 'models\node\NodeAppSfApi',
		'wfNode' => 'app::salesforce-api',
	    ],
	    'NodeTriggerSalesforce' => [
		'class' => 'models\node\NodeTriggerSalesforce',
		'wfNode' => 'trigger::salesforce',
	    ],
	    //CLD: 2026-11-12T16:00:00+02:00: HubSpot (one step per area, NodeAppHubSpot their base; the record trigger: a CRM search on a schedule), core for every account
	    'NodeAppHsRecords' => [
		'class' => 'models\node\NodeAppHsRecords',
		'wfNode' => 'app::hubspot-records',
	    ],
	    'NodeAppHsCrm' => [
		'class' => 'models\node\NodeAppHsCrm',
		'wfNode' => 'app::hubspot-crm',
	    ],
	    'NodeAppHsApi' => [
		'class' => 'models\node\NodeAppHsApi',
		'wfNode' => 'app::hubspot-api',
	    ],
	    'NodeTriggerHubSpot' => [
		'class' => 'models\node\NodeTriggerHubSpot',
		'wfNode' => 'trigger::hubspot',
	    ],
	    //CLD: 2026-11-12T23:30:00+02:00: Yousign (Signature Requests, Account, API, NodeAppYousign their base; the event trigger: Yousign's webhooks to /yousign/<token>), core for every account
	    'NodeAppYousignRequests' => [
		'class' => 'models\node\NodeAppYousignRequests',
		'wfNode' => 'app::yousign-requests',
	    ],
	    'NodeAppYousignAccount' => [
		'class' => 'models\node\NodeAppYousignAccount',
		'wfNode' => 'app::yousign-account',
	    ],
	    'NodeAppYousignApi' => [
		'class' => 'models\node\NodeAppYousignApi',
		'wfNode' => 'app::yousign-api',
	    ],
	    'NodeTriggerYousign' => [
		'class' => 'models\node\NodeTriggerYousign',
		'wfNode' => 'trigger::yousign',
		'endpoint' => 'yousign',
	    ],
	    //CLD: 2026-11-13T00:30:00+02:00: Infobip (one step per channel, NodeAppInfobip their base; the message trigger: Infobip's posts to /infobip/<token>), core for every account
	    'NodeAppInfobipSms' => [
		'class' => 'models\node\NodeAppInfobipSms',
		'wfNode' => 'app::infobip-sms',
	    ],
	    'NodeAppInfobipWhatsapp' => [
		'class' => 'models\node\NodeAppInfobipWhatsapp',
		'wfNode' => 'app::infobip-whatsapp',
	    ],
	    'NodeAppInfobipEmail' => [
		'class' => 'models\node\NodeAppInfobipEmail',
		'wfNode' => 'app::infobip-email',
	    ],
	    'NodeAppInfobip2fa' => [
		'class' => 'models\node\NodeAppInfobip2fa',
		'wfNode' => 'app::infobip-2fa',
	    ],
	    'NodeAppInfobipAccount' => [
		'class' => 'models\node\NodeAppInfobipAccount',
		'wfNode' => 'app::infobip-account',
	    ],
	    'NodeAppInfobipApi' => [
		'class' => 'models\node\NodeAppInfobipApi',
		'wfNode' => 'app::infobip-api',
	    ],
	    'NodeTriggerInfobip' => [
		'class' => 'models\node\NodeTriggerInfobip',
		'wfNode' => 'trigger::infobip',
		'endpoint' => 'infobip',
	    ],
	    //CLD: 2026-11-15T16:00:00+02:00: the email services: Brevo, Mailjet, Amazon SES (Email, Contacts or Account, API each; NodeAppEmailService their base; no trigger: their
	    //events reach the Webhook trigger), core for every account
	    'NodeAppBrevoEmail' => [
		'class' => 'models\node\NodeAppBrevoEmail',
		'wfNode' => 'app::brevo-email',
	    ],
	    'NodeAppBrevoContacts' => [
		'class' => 'models\node\NodeAppBrevoContacts',
		'wfNode' => 'app::brevo-contacts',
	    ],
	    'NodeAppBrevoApi' => [
		'class' => 'models\node\NodeAppBrevoApi',
		'wfNode' => 'app::brevo-api',
	    ],
	    'NodeAppMailjetEmail' => [
		'class' => 'models\node\NodeAppMailjetEmail',
		'wfNode' => 'app::mailjet-email',
	    ],
	    'NodeAppMailjetContacts' => [
		'class' => 'models\node\NodeAppMailjetContacts',
		'wfNode' => 'app::mailjet-contacts',
	    ],
	    'NodeAppMailjetApi' => [
		'class' => 'models\node\NodeAppMailjetApi',
		'wfNode' => 'app::mailjet-api',
	    ],
	    'NodeAppSesEmail' => [
		'class' => 'models\node\NodeAppSesEmail',
		'wfNode' => 'app::ses-email',
	    ],
	    'NodeAppSesAccount' => [
		'class' => 'models\node\NodeAppSesAccount',
		'wfNode' => 'app::ses-account',
	    ],
	    'NodeAppSesApi' => [
		'class' => 'models\node\NodeAppSesApi',
		'wfNode' => 'app::ses-api',
	    ],
	    //CLD: 2026-11-12T23:45:00+02:00: Zendesk (one step per area, NodeAppZendesk their base; the ticket trigger: a search on a schedule), core for every account
	    'NodeAppZendeskTickets' => [
		'class' => 'models\node\NodeAppZendeskTickets',
		'wfNode' => 'app::zendesk-tickets',
	    ],
	    'NodeAppZendeskUsers' => [
		'class' => 'models\node\NodeAppZendeskUsers',
		'wfNode' => 'app::zendesk-users',
	    ],
	    'NodeAppZendeskSetup' => [
		'class' => 'models\node\NodeAppZendeskSetup',
		'wfNode' => 'app::zendesk-setup',
	    ],
	    'NodeAppZendeskApi' => [
		'class' => 'models\node\NodeAppZendeskApi',
		'wfNode' => 'app::zendesk-api',
	    ],
	    'NodeTriggerZendesk' => [
		'class' => 'models\node\NodeTriggerZendesk',
		'wfNode' => 'trigger::zendesk',
	    ],
	    //CLD: 2026-11-12T14:00:00+02:00: Jira (one step per area, NodeAppJira their base; the issue trigger: a JQL search on a schedule), core for every account
	    'NodeAppJiraIssues' => [
		'class' => 'models\node\NodeAppJiraIssues',
		'wfNode' => 'app::jira-issues',
	    ],
	    'NodeAppJiraProjects' => [
		'class' => 'models\node\NodeAppJiraProjects',
		'wfNode' => 'app::jira-projects',
	    ],
	    'NodeAppJiraApi' => [
		'class' => 'models\node\NodeAppJiraApi',
		'wfNode' => 'app::jira-api',
	    ],
	    'NodeTriggerJira' => [
		'class' => 'models\node\NodeTriggerJira',
		'wfNode' => 'trigger::jira',
	    ],
	    //CLD: 2026-11-12T12:00:00+02:00: Nextcloud (one step per area, NodeAppNextcloud their base; the file trigger: a folder read on a schedule), core for every account
	    'NodeAppNxFiles' => [
		'class' => 'models\node\NodeAppNxFiles',
		'wfNode' => 'app::nextcloud-files',
	    ],
	    'NodeAppNxShares' => [
		'class' => 'models\node\NodeAppNxShares',
		'wfNode' => 'app::nextcloud-shares',
	    ],
	    'NodeAppNxUsers' => [
		'class' => 'models\node\NodeAppNxUsers',
		'wfNode' => 'app::nextcloud-users',
	    ],
	    'NodeAppNxTalk' => [
		'class' => 'models\node\NodeAppNxTalk',
		'wfNode' => 'app::nextcloud-talk',
	    ],
	    'NodeAppNxApi' => [
		'class' => 'models\node\NodeAppNxApi',
		'wfNode' => 'app::nextcloud-api',
	    ],
	    'NodeTriggerNextcloud' => [
		'class' => 'models\node\NodeTriggerNextcloud',
		'wfNode' => 'trigger::nextcloud',
	    ],
	    //CLD: 2026-11-21T21:00:00+02:00: commands on a server: SSH (Linux / Unix), Windows (PowerShell over WinRM), core for every account
	    'NodeAppSsh' => [
		'class' => 'models\node\NodeAppSsh',
		'wfNode' => 'app::ssh',
	    ],
	    'NodeAppWindows' => [
		'class' => 'models\node\NodeAppWindows',
		'wfNode' => 'app::windows',
	    ],
	    //CLD: 2026-11-22T12:00:00+02:00: log files: the Log watch trigger (new lines through SSH) and Log patterns (lines grouped, known ones matched), core for every account
	    'NodeTriggerLog' => [
		'class' => 'models\node\NodeTriggerLog',
		'wfNode' => 'trigger::log',
	    ],
	    'NodeAppLogPatterns' => [
		'class' => 'models\node\NodeAppLogPatterns',
		'wfNode' => 'app::logpatterns',
	    ],
	    //LDAP (search and change a directory), core for every account
	    'NodeAppLdap' => [
		'class' => 'models\node\NodeAppLdap',
		'wfNode' => 'app::ldap',
	    ],
	    'NodeAppClaude' => [
		'class' => 'models\node\NodeAppClaude',
		'wfNode' => 'app::claude',
	    ],
	    'NodeAppOpenAI' => [
		'class' => 'models\node\NodeAppOpenAI',
		'wfNode' => 'app::openai',
	    ],
	    //Lemonade AI (the OpenAI step's requests, on a Lemonade server) and Ollama (Ollama's own API)
	    'NodeAppLemonade' => [
		'class' => 'models\node\NodeAppLemonade',
		'wfNode' => 'app::lemonade',
	    ],
	    //CLD: 2026-11-12T23:55:00+02:00: Mistral (Mistral AI's API, OpenAI-compatible)
	    'NodeAppMistral' => [
		'class' => 'models\node\NodeAppMistral',
		'wfNode' => 'app::mistral',
	    ],
	    'NodeAppLmStudio' => [
		'class' => 'models\node\NodeAppLmStudio',
		'wfNode' => 'app::lmstudio',
	    ],
	    //CLD: 2026-11-15T21:47:55+02:00: vLLM (the OpenAI step's requests, on a vLLM server)
	    'NodeAppVllm' => [
		'class' => 'models\node\NodeAppVllm',
		'wfNode' => 'app::vllm',
	    ],
	    //CLD: 2026-11-15T21:50:13+02:00: LiteLLM (the OpenAI step's requests, on a LiteLLM proxy)
	    'NodeAppLiteLlm' => [
		'class' => 'models\node\NodeAppLiteLlm',
		'wfNode' => 'app::litellm',
	    ],
	    'NodeAppOllama' => [
		'class' => 'models\node\NodeAppOllama',
		'wfNode' => 'app::ollama',
	    ],
	    //Gemini (Google; the Gemini API)
	    'NodeAppGemini' => [
		'class' => 'models\node\NodeAppGemini',
		'wfNode' => 'app::gemini',
	    ],
	    //Knowledge base (add documents, search them by meaning and by words)
	    'NodeAppKnowledge' => [
		'class' => 'models\node\NodeAppKnowledge',
		'wfNode' => 'app::knowledge',
	    ],
	    'NodeAppTable' => [
		'class' => 'models\node\NodeAppTable',
		'wfNode' => 'app::table',
	    ],
	    'NodeAppSendEmail' => [
		'class' => 'models\node\NodeAppSendEmail',
		'wfNode' => 'app::send-email',
	    ],
	    //CLD: 2026-11-28T18:00:00+02:00: Send email (SMTP): the designed email sent through an SMTP server credential (Send email is its child: the installation's server)
	    'NodeAppSmtpEmail' => [
		'class' => 'models\node\NodeAppSmtpEmail',
		'wfNode' => 'app::smtp-email',
	    ],
	    'NodeAppWait' => [
		'class' => 'models\node\NodeAppWait',
		'wfNode' => 'app::wait',
	    ],
	    //the IMAP trigger is a regular step, Read emails
	    'NodeAppReadEmail' => [
		'class' => 'models\node\NodeAppReadEmail',
		'wfNode' => 'app::read-email',
	    ],
	    //the Google steps (Drive, Sheets, Gmail, Calendar, Docs), core for every account
	    'NodeAppGoogleDrive' => [
		'class' => 'models\node\NodeAppGoogleDrive',
		'wfNode' => 'app::google-drive',
	    ],
	    'NodeAppGoogleSheets' => [
		'class' => 'models\node\NodeAppGoogleSheets',
		'wfNode' => 'app::google-sheets',
	    ],
	    'NodeAppGmail' => [
		'class' => 'models\node\NodeAppGmail',
		'wfNode' => 'app::gmail',
	    ],
	    'NodeAppGoogleCalendar' => [
		'class' => 'models\node\NodeAppGoogleCalendar',
		'wfNode' => 'app::google-calendar',
	    ],
	    'NodeAppGoogleDocs' => [
		'class' => 'models\node\NodeAppGoogleDocs',
		'wfNode' => 'app::google-docs',
	    ],
	    //the Microsoft steps (Outlook Mail, Outlook Calendar, OneDrive / SharePoint, Excel, Teams), core for every account
	    'NodeAppOutlookMail' => [
		'class' => 'models\node\NodeAppOutlookMail',
		'wfNode' => 'app::outlook-mail',
	    ],
	    'NodeAppOutlookCalendar' => [
		'class' => 'models\node\NodeAppOutlookCalendar',
		'wfNode' => 'app::outlook-calendar',
	    ],
	    'NodeAppOneDrive' => [
		'class' => 'models\node\NodeAppOneDrive',
		'wfNode' => 'app::onedrive',
	    ],
	    'NodeAppExcel' => [
		'class' => 'models\node\NodeAppExcel',
		'wfNode' => 'app::excel',
	    ],
	    'NodeAppTeams' => [
		'class' => 'models\node\NodeAppTeams',
		'wfNode' => 'app::teams',
	    ],
    'NodeTriggerForm' => [
		'class' => 'models\node\NodeTriggerForm',
		'wfNode' => 'trigger::form',
	    ],
	    'NodeAppTask' => [
		'class' => 'models\node\NodeAppTask',
		'wfNode' => 'app::task',
	    ],
	    //talking to an agent: the Chat and Teams message triggers, Reply to chat
	    'NodeTriggerChat' => [
		'class' => 'models\node\NodeTriggerChat',
		'wfNode' => 'trigger::chat',
	    ],
	    'NodeTriggerTeams' => [
		'class' => 'models\node\NodeTriggerTeams',
		'wfNode' => 'trigger::teams',
		'channel' => 'teams',
	    ],
	    'NodeAppChatReply' => [
		'class' => 'models\node\NodeAppChatReply',
		'wfNode' => 'app::chatreply',
	    ],
	    //CLD: 2026-11-26T02:00:00+02:00: Okta (Users, Groups, Access, API; NodeAppOkta their base; the event trigger: the System Log on a schedule, or an event hook at /okta/<token>), core for every account
	    'NodeAppOktaUsers' => [
		'class' => 'models\node\NodeAppOktaUsers',
		'wfNode' => 'app::okta-users',
	    ],
	    'NodeAppOktaGroups' => [
		'class' => 'models\node\NodeAppOktaGroups',
		'wfNode' => 'app::okta-groups',
	    ],
	    'NodeAppOktaAccess' => [
		'class' => 'models\node\NodeAppOktaAccess',
		'wfNode' => 'app::okta-access',
	    ],
	    'NodeAppOktaApi' => [
		'class' => 'models\node\NodeAppOktaApi',
		'wfNode' => 'app::okta-api',
	    ],
	    'NodeTriggerOkta' => [
		'class' => 'models\node\NodeTriggerOkta',
		'wfNode' => 'trigger::okta',
		'endpoint' => 'okta',
	    ],
	    //CLD: 2026-11-26T01:00:00+02:00: Entra ID (Users, Groups, Access, API; NodeAppEntra their base; the change trigger: delta queries on a schedule, or Graph's notifications at /entra/<token>), core for every account
	    'NodeAppEntraUsers' => [
		'class' => 'models\node\NodeAppEntraUsers',
		'wfNode' => 'app::entra-users',
	    ],
	    'NodeAppEntraGroups' => [
		'class' => 'models\node\NodeAppEntraGroups',
		'wfNode' => 'app::entra-groups',
	    ],
	    'NodeAppEntraAccess' => [
		'class' => 'models\node\NodeAppEntraAccess',
		'wfNode' => 'app::entra-access',
	    ],
	    'NodeAppEntraApi' => [
		'class' => 'models\node\NodeAppEntraApi',
		'wfNode' => 'app::entra-api',
	    ],
	    'NodeTriggerEntra' => [
		'class' => 'models\node\NodeTriggerEntra',
		'wfNode' => 'trigger::entra',
		'endpoint' => 'entra',
	    ],
	    //CLD: 2026-11-26T00:00:00+02:00: GitLab (Issues, Merge Requests, Repository, Pipelines, API; NodeAppGitLab their base; the event trigger: a webhook at /gitlab/<token>, or polling), core for every account
	    'NodeAppGitLabIssues' => [
		'class' => 'models\node\NodeAppGitLabIssues',
		'wfNode' => 'app::gitlab-issues',
	    ],
	    'NodeAppGitLabMergeRequests' => [
		'class' => 'models\node\NodeAppGitLabMergeRequests',
		'wfNode' => 'app::gitlab-merge-requests',
	    ],
	    'NodeAppGitLabRepository' => [
		'class' => 'models\node\NodeAppGitLabRepository',
		'wfNode' => 'app::gitlab-repository',
	    ],
	    'NodeAppGitLabPipelines' => [
		'class' => 'models\node\NodeAppGitLabPipelines',
		'wfNode' => 'app::gitlab-pipelines',
	    ],
	    'NodeAppGitLabApi' => [
		'class' => 'models\node\NodeAppGitLabApi',
		'wfNode' => 'app::gitlab-api',
	    ],
	    'NodeTriggerGitLab' => [
		'class' => 'models\node\NodeTriggerGitLab',
		'wfNode' => 'trigger::gitlab',
		'endpoint' => 'gitlab',
	    ],
	    //CLD: 2026-11-25T21:00:00+02:00: GitHub (Issues, Pull Requests, Repository, Actions, API; NodeAppGitHub their base; the event trigger: a webhook at /github/<token>, or polling), core for every account
	    'NodeAppGitHubIssues' => [
		'class' => 'models\node\NodeAppGitHubIssues',
		'wfNode' => 'app::github-issues',
	    ],
	    'NodeAppGitHubPulls' => [
		'class' => 'models\node\NodeAppGitHubPulls',
		'wfNode' => 'app::github-pulls',
	    ],
	    'NodeAppGitHubRepository' => [
		'class' => 'models\node\NodeAppGitHubRepository',
		'wfNode' => 'app::github-repository',
	    ],
	    'NodeAppGitHubActions' => [
		'class' => 'models\node\NodeAppGitHubActions',
		'wfNode' => 'app::github-actions',
	    ],
	    'NodeAppGitHubApi' => [
		'class' => 'models\node\NodeAppGitHubApi',
		'wfNode' => 'app::github-api',
	    ],
	    'NodeTriggerGitHub' => [
		'class' => 'models\node\NodeTriggerGitHub',
		'wfNode' => 'trigger::github',
		'endpoint' => 'github',
	    ],
	    //CLD: 2026-11-25T18:00:00+02:00: S3 storage (Objects, Links, Buckets, API; NodeAppS3 their base; the object trigger: polling, or S3's event notifications through SNS at /s3/<token>), core for every account
	    'NodeAppS3Objects' => [
		'class' => 'models\node\NodeAppS3Objects',
		'wfNode' => 'app::s3-objects',
	    ],
	    'NodeAppS3Links' => [
		'class' => 'models\node\NodeAppS3Links',
		'wfNode' => 'app::s3-links',
	    ],
	    'NodeAppS3Buckets' => [
		'class' => 'models\node\NodeAppS3Buckets',
		'wfNode' => 'app::s3-buckets',
	    ],
	    'NodeAppS3Api' => [
		'class' => 'models\node\NodeAppS3Api',
		'wfNode' => 'app::s3-api',
	    ],
	    'NodeTriggerS3' => [
		'class' => 'models\node\NodeTriggerS3',
		'wfNode' => 'trigger::s3',
		'endpoint' => 's3',
	    ],
	    //CLD: 2026-11-25T14:00:00+02:00: Slack (one step per area, NodeAppSlack their base; the message trigger: an agent conversation, events at /slack/<token> or polling), core for every account
	    'NodeAppSlackMessages' => [
		'class' => 'models\node\NodeAppSlackMessages',
		'wfNode' => 'app::slack-messages',
	    ],
	    'NodeAppSlackChannels' => [
		'class' => 'models\node\NodeAppSlackChannels',
		'wfNode' => 'app::slack-channels',
	    ],
	    'NodeAppSlackUsers' => [
		'class' => 'models\node\NodeAppSlackUsers',
		'wfNode' => 'app::slack-users',
	    ],
	    'NodeAppSlackFiles' => [
		'class' => 'models\node\NodeAppSlackFiles',
		'wfNode' => 'app::slack-files',
	    ],
	    'NodeAppSlackApi' => [
		'class' => 'models\node\NodeAppSlackApi',
		'wfNode' => 'app::slack-api',
	    ],
	    'NodeTriggerSlack' => [
		'class' => 'models\node\NodeTriggerSlack',
		'wfNode' => 'trigger::slack',
		'endpoint' => 'slack',
		'channel' => 'slack',
	    ],
	    //Run a workflow (starts a workflow that starts with Called by a workflow; waits for its outputs, or continues)
	    'NodeAppWorkflow' => [
		'class' => 'models\node\NodeAppWorkflow',
		'wfNode' => 'app::workflow',
	    ],
	    //the designer's Assistant: the account's settings, its spending per month, the conversation of each workflow
	    'AssistantSettings' => [
		'class' => 'models\assistant\AssistantSettings',
	    ],
	    'AssistantUsage' => [
		'class' => 'models\assistant\AssistantUsage',
	    ],
	    //what an account's agents may do (Account settings > AI), what its AI steps spent this month (own keys)
	    'AgentPolicy' => [
		'class' => 'models\agent\AgentPolicy',
		'name' => 'AI policy',
	    ],
	    'AgentUsage' => [
		'class' => 'models\agent\AgentUsage',
	    ],
	    //the traces of the AI steps' visits (the Executions panel)
	    'AgentTrace' => [
		'class' => 'models\agent\AgentTrace',
		'auditLog' => false,
	    ],
	    //a workflow's test cases and test runs (util\agent\TestRuns); the audit log has named actions for them (EvalController): a case's inputs are large
	    'WfTestCase' => [
		'class' => 'models\wf\WfTestCase',
		'auditLog' => false,
	    ],
	    'WfTestRun' => [
		'class' => 'models\wf\WfTestRun',
		'auditLog' => false,
	    ],
	    //the conversations with agents, their messages
	    'AgentConversation' => [
		'class' => 'models\agent\AgentConversation',
		'auditLog' => false,
	    ],
	    'AgentMessage' => [
		'class' => 'models\agent\AgentMessage',
		'auditLog' => false,
	    ],
	    //the MCP servers (util\mcp\Servers): the servers an account may use, the sessions open;
	    //the data migrations done in this database (util\Migrations, sys::migrate); not in the audit log: the installation's, not an account's
	    'Migration' => [
		'class' => 'models\Migration',
		'auditLog' => false,
	    ],
	    'McpServerAccess' => [
		'class' => 'models\mcp\McpServerAccess',
	    ],
	    'McpServerSlot' => [
		'class' => 'models\mcp\McpServerSlot',
	    ],
	    //what a polling trigger remembers between its checks (Veeam event); an account's inbound mail prefix (the Email inbound addresses)
	    'InboundMailSettings' => [
		'class' => 'models\InboundMailSettings',
	    ],
	    'TriggerState' => [
		'class' => 'models\TriggerState',
	    ],
	    //the conversations with the Assistant: not in the audit log (deleting a workflow would copy its conversation there, SOC2.md gap 11; the writes the Assistant makes are
	    //recorded as the person's)
	    'AssistantConversation' => [
		'class' => 'models\assistant\AssistantConversation',
		'auditLog' => false,
	    ],
	    //the IMAP trigger's check state and the Human task's tasks; the check state is not in the audit log
	    'MailPoll' => [
		'class' => 'models\MailPoll',
		'auditLog' => false,
	    ],
	    //the files the FTP / SFTP step has taken ("Only new files"); not in the audit log
	    'RemoteFileState' => [
		'class' => 'models\RemoteFileState',
		'auditLog' => false,
	    ],
	    'WfTask' => [
		'class' => 'models\wf\WfTask',
	    ],
	    //the LDAP sign-in: an account's settings, the users who are LDAP users
	    'LdapSettings' => [
		'class' => 'models\LdapSettings',
	    ],
	    'LdapLink' => [
		'class' => 'models\LdapLink',
	    ],
	    //the SAML single sign-on: an account's settings, the users who are SSO users, the requests waiting for their response, the assertions used (not in the audit log)
	    'SamlSettings' => [
		'class' => 'models\saml\SamlSettings',
	    ],
	    'SamlLink' => [
		'class' => 'models\saml\SamlLink',
	    ],
	    'SamlRequest' => [
		'class' => 'models\saml\SamlRequest',
		'auditLog' => false,
	    ],
	    'SamlReplay' => [
		'class' => 'models\saml\SamlReplay',
		'auditLog' => false,
	    ],

	];
    }
}