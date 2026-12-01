<?php namespace DE\RUB\JSInjectorExternalModule;

use ExternalModules\AbstractExternalModule;

/**
 * ExternalModule class for Javascript Injector.
 */
class JSInjectorExternalModule extends AbstractExternalModule {

    #region Hooks

    function redcap_every_page_before_render($pid) {

        $page = defined("PAGE") ? PAGE : "";
        if (!$pid) return;

        $su_only = $this->framework->getSystemSetting("su_only") ?? false;
        $is_su = defined("SUPER_USER") ? SUPER_USER : false;
        if (!$su_only || $is_su) return;

        switch ($page) {
            case "ajax/export-settings.php": {
                // Remove JS Injector from the list of modules to export settings for.
                $_POST["prefixes"] = array_filter($_POST["prefixes"] ?? [], function($prefix) {
                    return $prefix !== $this->PREFIX;
                });
            }
            break;
            case "ajax/import-settings.php": {
                $manager_import = realpath(APP_PATH_EXTMOD . "manager/ajax/import-settings.php");
                if ($manager_import === false || $manager_import !== realpath($_SERVER["SCRIPT_FILENAME"] ?? "")) {
                    break;
                }
                $archive_path = $_FILES["file"]["tmp_name"] ?? "";
                if ($archive_path === "") break;

                try {
                    $message = is_string($archive_path) && is_uploaded_file($archive_path)
                        ? $this->filterSettingsImportArchive($archive_path)
                        : "Unable to verify the module settings archive.";
                } catch (\Throwable $e) {
                    $message = "Unable to verify the module settings archive.";
                }
                if ($message !== null) {
                    $this->framework->exitAfterHook();
                    header("Content-Type: application/json");
                    print json_encode(["message" => $message]);
                }
            }
            break;
        }

    }

    function validateSettings($settings) {
        $pid = $this->framework->getProjectId();
        if (!$pid) return;

        $su_only = $this->framework->getSystemSetting("su_only") ?? false;
        $is_su = defined("SUPER_USER") ? SUPER_USER : false;

        if ($su_only && !$is_su) {
            return("You do not have permission to save settings for this module.");
        }
    }


    // Workaround for the redcap_module_system_change_version hook not working
    function redcap_module_link_check_display($project_id, $link) {
        if ($this->getSystemSetting("v1-upgrade") != "done") {
            $this->convert_v1_settings();
        }
        return null;
    }

    // Perform settings upgrade to v2 model
    function redcap_module_system_change_version($version, $old_version) {
        $major = explode(".", trim($old_version, "v"))[0] * 1;
        if ($major == 1) {
            $this->convert_v1_settings();
        }
    }

    // Insert JSMO name into config dialog
    function redcap_module_configuration_settings($project_id, $settings) {
        $key = $project_id == null ? "sys-jsmo-info" : "proj-jsmo-info";
        $jsmo = $this->getJavascriptModuleObjectName();
        foreach ($settings as &$setting) {
            foreach ($setting["sub_settings"] as &$sub_setting) {
                if ($sub_setting["key"] === $key) {
                    $sub_setting["name"] = str_replace("#JSMO#", $jsmo, $sub_setting["name"]);
                }
            }
        }
        return $settings;
    }

    // Set some defaults
    function redcap_module_save_configuration($project_id) {
        $snippets = $project_id == null ? $this->getSystemSetting("sys-jsmo") : $this->getProjectSetting("proj-jsmo");
        $defaults = $project_id == null ? [
            "sys-order" => "file-first",
        ] : [
            "proj-order" => "file-first",
        ];
        $values = [];
        $update_needed = [];
        foreach ($defaults as $name => $_) {
            $values[$name] = $project_id == null ? $this->getSystemSetting($name) : $this->getProjectSetting($name);
            foreach ($snippets as $idx => $_) {
                if (($values[$name][$idx] ?? null) === null) {
                    $values[$name][$idx] = $defaults[$name];
                    $update_needed[$name] = true;
                }
            }
            ksort($values[$name]);
        }
        foreach ($update_needed as $name => $_) {
            if ($project_id == null) {
                $this->setSystemSetting($name, $values[$name]);
            }
            else {
                $this->setProjectSetting($name, $values[$name]);
            }
        }
    }

    // Set visibility of Configure button in projects
    function redcap_module_configure_button_display() {
        if ($this->getSystemSetting("su_only") && !SUPER_USER) return null;
        return true;
    }

    // Determine context and inject
    function redcap_every_page_top ($project_id = null) {
        $page = defined("PAGE") ? PAGE : "";
        $instrument = null;
        $context = [
            "cc" => false,
            "todo" => false,
            "langs" => false,
            "browseprojects" => false,
            "browseusers" => false,
            "edituser" => false,
            "emailusers" => false,
            "login" => false,
            "php" => false,
            "psp" => false,
            "rsd" => false,
            "aer" => false,
            "rhp" => false,
            "data_entry" => false,
            "survey" => false,
            "report" => false,
            "db" => false,
            "dbp" => false,
            "home" => false, // Home
            "mp" => false, // My Projects
            "np" => false, // New Project
            "hf" => false, // Help & FAQ
            "tv" => false, // Training Videos
            "send" => false, // Send-It
            "sd" => false, // Sponsor Dashboard
        ];

        // System context
        if ($project_id == null) {
            if (!defined("USERID")) {
                $context["login"] = true;
            }
            else {
                if ($page === "ToDoList/index.php") {
                    $context["todo"] = true;
                    $context["cc"] = true;
                }
                else if ($page === "LanguageUpdater/index.php") {
                    $context["langs"] = true;
                    $context["cc"] = true;
                }
                else if ($page === "ControlCenter/view_projects.php") {
                    $context["browseprojects"] = true;
                    $context["cc"] = true;
                }
                else if ($page === "ControlCenter/view_users.php") {
                    $context["browseusers"] = true;
                    $context["cc"] = true;
                }
                else if ($page === "ControlCenter/create_user.php") {
                    $context["edituser"] = true;
                    $context["cc"] = true;
                }
                else if ($page === "ControlCenter/email_users.php") {
                    $context["emailusers"] = true;
                    $context["cc"] = true;
                }
                else if (starts_with($page, "ControlCenter/")) {
                    $context["cc"] = true;
                }
                else if ($page === "FhirStatsController:index") {
                    $context["cc"] = true;
                }
                else if ($page === "MultiLanguageController:systemConfig") {
                    $context["cc"] = true;
                }
                else if (self::IsSystemExternalModulesManager($page)) {
                    $context["cc"] = true;
                }
                else if ($page === "SendItController:upload") {
                    $context["send"] = true;
                }
                else if ($page === "index.php") {
                    if (isset($_GET["action"])) {
                        if ($_GET["action"] == "user_sponsor_dashboard") {
                            $context["sd"] = true;
                        }
                        elseif ($_GET["action"] == "myprojects") {
                            $context["mp"] = true;
                        }
                        elseif ($_GET["action"] == "create") {
                            $context["np"] = true;
                        }
                        elseif ($_GET["action"] == "help") {
                            $context["hf"] = true;
                        }
                        elseif ($_GET["action"] == "training") {
                            $context["tv"] = true;
                        }
                    }
                    else if (empty($_GET)) {
                        $context["home"] = true;
                    }
                }
            }
        }
        // Project context
        else {
            $Proj = new \Project();
            if ($page === "surveys/index.php") {
                if (isset($_GET["page"])) {
                    $context["survey"] = true;
                    $instrument = isset($Proj->forms[$_GET["page"]]) ? $_GET["page"] : null;
                }
                else if (isset($_GET["__dashboard"])) {
                    $context["dbp"] = true;
                }
            }
            else if (!defined("USERID")) {
                $context["login"] = true;
            }
            else {
                if ($page === "DataEntry/index.php") {
                    $context["data_entry"] = true;
                    $instrument = isset($Proj->forms[$_GET["page"]]) ? $_GET["page"] : null;
                }
                else if ($page == "index.php") {
                    $context["php"] = true;
                }
                else if ($page == "ProjectSetup/index.php") {
                    $context["psp"] = true;
                }
                else if ($page == "DataEntry/record_status_dashboard.php") {
                    $context["rsd"] = true;
                }
                else if ($page == "DataEntry/record_home.php") {
                    if (isset($_GET["id"])) {
                        $context["rhp"] = true;
                    }
                    else {
                        $context["aer"] = true;
                    }
                }
                else if ($page == "ProjectDashController:view") {
                    $context["db"] = true;
                }
                else if ($page == "DataExport/index.php" && isset($_GET["report_id"]) && !isset($_GET["addedit"])) {
                    $context["report"] = true;
                }
            }
        }
        // Inject
        $this->inject_js($project_id, $context, $instrument);

        // Disable JS on export module settings list if su_only is set and the user is not a super user
        if ($project_id && $page === "manager/project.php") {
            $su_only = $this->framework->getSystemSetting("su_only") ?? false;
            $is_su = defined("SUPER_USER") ? SUPER_USER : false;
            if ($su_only && !$is_su) {
                print \RCView::script("\$(\"#external-modules-export-settings-modal input[value='{$this->PREFIX}']\").attr('disabled', true).parent().css('color', 'gray');", true);
            }
        }
    }

    #endregion

    /**
     * Inject JS code based on context.
     *
     * @param string|null $project_id
     * @param array $context
     * @param string $instrument
     */
    function inject_js($project_id, $context, $instrument) {

        // Get "work schedule" ;)
        $snippets = $this->parse_settings($project_id, array_keys($context));

        // Get URL
        $url = $_SERVER["REQUEST_URI"];

        // Determine if this is a "named" context
        $named_context = array_reduce($context, function($carry, $item) {
            return $carry || $item;
        }, false);
        // Then, get the context name
        $context_names = array_keys(array_filter($context, function($v) {
            return $v;
        }));

        $inject_jsmo = false;
        $debug_jsmo = false;

        // Verify snippets
        $snippets_to_inject = [];
        foreach ($snippets as $snippet) {
            $inject = false;
            $reject = false;

            // Project context? Check project list and enabled state, but not for "login"
            if ($project_id != null && !in_array("login", $context_names, true)) {
                if (!$snippet["proj-enabled"]) {
                    $reject = true;
                }
                else if ($snippet["proj-limit"] == "include") {
                    if (!in_array($project_id, $snippet["proj-list"], true)) {
                        $reject = true;
                    }
                }
                else if ($snippet["proj-limit"] == "exclude") {
                    if (in_array($project_id, $snippet["proj-list"], true)) {
                        $reject = true;
                    }
                }
            }
            else {
                if (!$snippet["sys-enabled"]) {
                    $reject = true;
                }
            }
            // Rejected? Continue to next item
            if ($reject) continue;

            // Page type / context
            if ($named_context) {
                // Check if there is a named match
                foreach ($context_names as $this_ctx) {
                    // Additionally evaluate form for data entry and survey pages
                    $instrument_check = true;
                    if ($snippet["type"] == "proj" && in_array($this_ctx, ["data_entry","survey"], true)) {
                        if (count($snippet["form-list"])) {
                            $instrument_check = in_array($instrument, $snippet["form-list"], true);
                        }
                    }
                    $inject = $inject || ($snippet["ctx"][$this_ctx] && $instrument_check);
                }
            }
            else {
                // Check if the snippet should always be injected
                $inject = $snippet["ctx"][$project_id == null ? "sysall" : "projall"];
            }
            // Custom URL - this takes precence over all
            if (count($snippet["custom-reject"] ?? [])) {
                $reject = $this->test_custom_url($url, $snippet["custom-reject"]);
                if ($reject) continue;
            }
            if (count($snippet["custom-inject"] ?? [])) {
                $inject = $inject || $this->test_custom_url($url, $snippet["custom-inject"]);
            }
            // Inject
            if ($inject) {
                $snippets_to_inject[] = $snippet;
                $inject_jsmo = $inject_jsmo || $snippet["jsmo"];
                $debug_jsmo = $debug_jsmo || ($snippet["jsmo"] && $snippet["debug"]);
            }
        }

        // JSMO
        if ($inject_jsmo) {
            $this->initializeJavascriptModuleObject();
            if ($debug_jsmo) {
                $jsmo_name = $this->framework->getJavascriptModuleObjectName();
                print "<script>console.log('JS Injector: Injected JavascriptModuleObject \"{$jsmo_name}\"', {$jsmo_name});</script>\n";
            }
        }

        // Inject snippets (after JSMO)
        foreach ($snippets_to_inject as $snippet) {
            // Add debug info
            $info = $snippet["debug"] ? " data-from=\"REDCap JavaScript Injector {$this->VERSION}\"" : "";
            $context = $snippet["debug"] ? " data-context=\"{$snippet["type"]}\"" : "";
            $name = $snippet["debug"]
                ? ' data-name="' . htmlspecialchars($snippet["name"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") . '"'
                : "";
            // Actual injection
            $injections = [];
            if (strlen(trim($snippet["code"]))) {
                $type = $snippet["debug"] ? " data-type=\"code\"" : "";
                $injections[$snippet["file-first"] ? 2 : 1] = "<script{$info}{$context}{$name}{$type}>\n\t{$snippet["code"]}\n</script>";
            }
            if ($snippet["code-file"]) {
                $type = $snippet["debug"] ? " data-type=\"code-file\"" : "";
                list($_, $_, $code_file_contents) = \Files::getEdocContentsAttributes($snippet["code-file"]);
                $injections[$snippet["file-first"] ? 1 : 2] = "<script{$info}{$context}{$name}{$type}>\n\t{$code_file_contents}\n</script>";
            }
            ksort($injections);
            print join("\n", $injections);
            // More debug info, after the fact
            if ($snippet["debug"]) {
                $encoded_name = json_encode(
                    $snippet["name"],
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
                );
                print "<script>console.log('JS Injector: Injected snippet \"' + {$encoded_name} + '\"');</script>\n";
            }
        }
    }

    #region Settings Parser

    /**
     * Parses project and system settings into a useable format.
     * @param string|null $project_id 
     * @return array 
     */
    function parse_settings($project_id, $contexts) {
        // Make a list of all snippets
        $snippets = [];
        // Load settings
        $ss = $this->getSystemSettings();
        $ps = $project_id == null ? [ "proj-snippet" => []] : $this->getProjectSettings($project_id);
        // Parse system settings
        foreach ($ss["sys-snippet"]["system_value"] as $i => $_) {
            $snippet = [
                "type" => "sys"
            ];
            $snippet["name"] = $ss["sys-name"]["system_value"][$i];
            if (empty($snippet["name"])) {
                $snippet["name"] = "<unnamed>";
            }
            $snippet["jsmo"] = $ss["sys-jsmo"]["system_value"][$i] == true;
            $snippet["debug"] = $ss["sys-debug"]["system_value"][$i] == true;
            $snippet["code"] = $ss["sys-code"]["system_value"][$i] ?? "";
            $snippet["code-file"] = $ps["sys-code-file"][$i];
            $snippet["file-first"] = $ps["sys-order"][$i] == "file-first";
            $snippet["sys-enabled"] = $ss["sys-enabled"]["system_value"][$i] == true;
            $snippet["proj-enabled"] = $ss["sys-proj-enabled"]["system_value"][$i] == true;
            $snippet["proj-limit"] = "all";
            $snippet["proj-list"] = [];
            $snippet["form-list"] = [];
            if ($snippet["proj-enabled"]) {
                $limit = $ss["sys-proj-limit"]["system_value"][$i];
                $snippet["proj-limit"] = in_array($limit, ["include","exclude"], true) ? $limit : "all";
                $snippet["proj-list"] = array_unique(explode(",", trim($ss["sys-proj-list"]["system_value"][$i] ?? "")));
            }
            $snippet["ctx"]["projall"] = $ss["sys-proj-context_all"]["system_value"][$i] == true;
            $snippet["ctx"]["sysall"] = $ss["sys-context_all"]["system_value"][$i] == true;
            foreach ($contexts as $this_context) {
                $snippet["ctx"][$this_context] = false;
            }
            foreach ($ss as $this_key => $_) {
                if (strpos($this_key, "_") === false) continue;
                $this_context = explode("_", $this_key, 2)[1];
                if (in_array($this_context, $contexts, true)) {
                    $val = $ss[$this_key]["system_value"][$i];
                    if ($val == "include") {
                        $snippet["ctx"][$this_context] = true;
                    }
                    else if ($val <> "exclude") {
                        $snippet["ctx"][$this_context] = contains($this_key, "proj-context") ? $snippet["ctx"]["projall"] : $snippet["ctx"]["sysall"];
                    }
                }
            }
            $snippets[] = $snippet;
        }
        // Parse project settings
        foreach ($ps["proj-snippet"] as $i => $_) {
            $snippet = [
                "type" => "proj"
            ];
            $snippet["name"] = $ps["proj-name"][$i];
            if (empty($snippet["name"])) {
                $snippet["name"] = "<unnamed>";
            }
            $snippet["sys-enabled"] = false;
            $snippet["proj-enabled"] = $ps["proj-enabled"][$i] == true;
            $snippet["jsmo"] = $ps["proj-jsmo"][$i] == true;
            $snippet["debug"] = $ps["proj-debug"][$i] == true;
            $snippet["code"] = $ps["proj-code"][$i];
            $snippet["code-file"] = $ps["proj-code-file"][$i];
            $snippet["file-first"] = $ps["proj-order"][$i] == "file-first";
            $snippet["proj-limit"] = "include";
            $snippet["proj-list"] = [$project_id];
            $snippet["form-list"] = array_filter($ps["proj-instruments"][$i], function($item) {
                return !empty($item);
            });
            $snippet["custom-inject"] = array_filter(array_map("trim", explode("\n", $ps["proj-custom-inject"][$i])), "strlen");
            $snippet["custom-reject"] = array_filter(array_map("trim", explode("\n", $ps["proj-custom-reject"][$i])), "strlen");
            $snippet["ctx"]["projall"] = $ps["proj-context_all"][$i] == true;
            $snippet["ctx"]["sysall"] = false;
            foreach ($contexts as $this_context) {
                $snippet["ctx"][$this_context] = false;
            }
            foreach ($ps as $this_key => $this_val) {
                if (starts_with($this_key, "proj-context")) {
                    $context_parts = explode("_", $this_key, 2);
                    $this_context = array_pop($context_parts);
                    if (in_array($this_context, $contexts, true)) {
                        if ($this_val[$i] == "include") {
                            $snippet["ctx"][$this_context] = true;
                        }
                        else if ($this_val[$i] <> "exclude") {
                            $snippet["ctx"][$this_context] = $snippet["ctx"]["projall"];
                        }
                    }
                }
            }
            $snippets[] = $snippet;
        }
        return $snippets;
    }

    #endregion

    #region Legacy (v1) Settings Conversion

    /**
     * Converts legacy v1 project settings to the new v2 model
     * @return void 
     */
    private function convert_v1_settings() {
        $projects = $this->getProjectsWithModuleEnabled(true);
        // Process each project where the module is enabled
        foreach ($projects as $pid) {
            $old = $this->getProjectSettings($pid);
            if (is_array($old["js"]) && count($old["js"])) {
                // Prepare new settings format
                $new = [
                    "enabled" => true,
                    "reserved-hide-from-non-admins-in-project-list" => $old["reserved-hide-from-non-admins-in-project-list"],
                    // Removes legacy settings
                    "js" => null,
                    "js_enabled" => null,
                    "js_type" => null,
                    "js_instruments" => null,
                    "js_code" => null
                ];
                foreach ($old["js"] as $i => $_) {
                    $new["proj-snippet"][$i] = true;
                    $new["proj-enabled"][$i] = $old["js_enabled"][$i];
                    $new["proj-jsmo"][$i] = false;
                    $new["proj-debug"][$i] = false;
                    // Set default contexts
                    $new["proj-context_all"][$i] = false;
                    $new["proj-context_php"][$i] = null;
                    $new["proj-context_psp"][$i] = null;
                    $new["proj-context_rsd"][$i] = null;
                    $new["proj-context_aer"][$i] = null;
                    $new["proj-context_rhp"][$i] = null;
                    $new["proj-context_data_entry"][$i] = null;
                    $new["proj-context_survey"][$i] = null;
                    $new["proj-context_report"][$i] = null;
                    $new["proj-context_db"][$i] = null;
                    $new["proj-context_dbp"][$i] = null;
                    // Convert legacy type to contexts
                    switch ($old["js_type"][$i]) {
                        case "all":
                            $new["proj-context_all"][$i] = true;
                            break;
                        case "survey,data_entry":
                            $new["proj-context_data_entry"][$i] = "include";
                            $new["proj-context_survey"][$i] = "include";
                            break;
                        default:
                            $new["proj-context_" . $old["js_type"][$i]][$i] = "include";
                            break;
                    }
                    $new["proj-instruments"][$i] = $old["js_instruments"][$i];
                    $new["proj-code"][$i] = $old["js_code"][$i];
                }
                // Store converted settings
                $this->setProjectSettings($new, $pid);
            }
        }
        // Workaround for version-change hook not working
        $this->setSystemSetting("v1-upgrade", "done");
    }

    #endregion

    #region Helpers

    private function filterSettingsImportArchive(string $archive_path): ?string {
        $zip = new \ZipArchive();
        if (@$zip->open($archive_path) !== true) {
            return "Unable to verify the module settings archive.";
        }

        $entries_to_remove = [];
        $has_other_settings = false;
        $save_changes = false;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                // The importer checks extracted paths. Reject paths that ZIP extraction could rewrite.
                if ($name === false || $name === "" || preg_match('~(?:^/|//|(?:^|/)\.{1,2}(?:/|$))~', $name)
                        || strpos($name, "\\") !== false || strpos($name, "\0") !== false
                        || (DIRECTORY_SEPARATOR === "\\" && preg_match('~[:]|[. ](?:/|$)~', $name))) {
                    return "The module settings archive contains an invalid entry path.";
                }

                $parts = explode("/", $name, 3);
                if (strcasecmp($parts[0], "modules") !== 0 || empty($parts[1])) continue;
                if ($parts[1] === $this->PREFIX) {
                    $entries_to_remove[] = $i;
                } elseif (($parts[2] ?? null) === "settings.json") {
                    $has_other_settings = true;
                }
            }

            if (!$entries_to_remove) return null;
            if (!$has_other_settings) {
                return "Only super-users can import settings for REDCap JavaScript Injector.";
            }

            // The framework copies attachments referenced by imported modules. Leave shared files in the ZIP.
            foreach ($entries_to_remove as $index) {
                if (!$zip->deleteIndex($index)) {
                    return "Unable to remove REDCap JavaScript Injector from the module settings archive.";
                }
            }
            $save_changes = true;
        } finally {
            if (!$save_changes) $zip->unchangeAll();
            $closed = @$zip->close();
        }

        return $closed ? null : "Unable to save the filtered module settings archive.";
    }

    public static function IsSystemExternalModulesManager($page) {
        return (strpos($page, "manager/control_center.php") !== false);
    }

    public static function IsProjectExternalModulesManager($page) {
        return (strpos($page, "manager/project.php") !== false);
    }

    /**
     * Tests if a URL matches a list of criteria
     * @param string $url 
     * @param string[] $criteria 
     * @return bool 
     */
    private static function test_custom_url($url, $criteria) {
        $match = false;
        foreach ($criteria as $line) {
            $parts = array_filter(array_map("trim", explode(" ", $line)), "strlen");
            $all_parts_present = count($parts) > 0;
            foreach ($parts as $part) {
                $all_parts_present = $all_parts_present && (strpos($url, $part) !== false);
            }
            $match = $match || $all_parts_present;
        }
        return $match;
    }

    #endregion

}
