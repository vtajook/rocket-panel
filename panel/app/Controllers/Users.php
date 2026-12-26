<?php

/**
 * By RocketAp
 * Github: https://github.com/rocket-ap
 */

namespace App\Controllers;

use \App\Libraries\UserShell;
use \App\Agency\Agency;
use \App\Agency\Sales;
use \App\Agency\AgencyException;

class Users extends BaseController
{


    public function logout($request, $response, $args)
    {
        container()->session->delete('admin_login');
        container()->session->delete('userInfo');

        return $response->withHeader('Location', baseUrl('login'));
    }

    public function notFoundPage($request, $response)
    {
        enqueueStyleHeader(assets("css/404.css"));

        $response = new \Slim\Http\Response(404);
        $this->setResponse($response);
        $this->templateName = "layouts/404-layout.php";
        $viewData = array();
        $viewData["pageTitle"] = "404";
        return $this->render($viewData);
    }


    public function index($request, $response, $args)
    {
        enqueueScriptFooter(assets("vendor/jquery-validate/jquery.validate.min.js"));
        enqueueScriptFooter(assets("vendor/datepicker/datepicker.min.js"));
        enqueueScriptFooter(assets("vendor/datatable/datatables.js"));

        enqueueStyleHeader(assets("vendor/datepicker/datepicker.min.css"));
        enqueueStyleHeader(assets("vendor/datatable/datatables.css"));

        $status     = $request->getQueryParam("status");
        if (getAdminRole() == "admin" && $request->getQueryParam("owner") !== null) {
            $owner = trim((string) $request->getQueryParam("owner"));
            if ($owner === "" || !db('admins')->where('username', $owner)->exists()) {
                session()->delete("users_owner");
            } else {
                session()->set("users_owner", $owner);
            }
        }

        $viewData   = [];
        $viewData["activeStatus"]   = $status;
        $viewData["ownerFilter"]    = getAdminRole() == "admin" ? (string) session()->get("users_owner") : "";
        $viewData["ownerList"]      = getAdminRole() == "admin" ? db('admins')->orderBy('username')->pluck('username')->toArray() : [];
        $viewData["nodeList"]       = (getAdminRole() == "admin" && \App\Libraries\Nodes::ensureSchema()) ? \App\Libraries\Nodes::all() : [];
        $viewData["canFairUse"]     = getAdminRole() == "admin" && $this->agent() === null;
        $viewData["pageTitle"]      = "مدیریت کاربران";
        $viewData["viewContent"]    = "users/index.php";
        $viewData["activeMenu"]     = "users";
        $viewData["activePage"]     = "users";
        $this->render($viewData);
    }

    public function online($request, $response, $args)
    {
        enqueueScriptFooter(assets("vendor/jquery-validate/jquery.validate.min.js"));
        enqueueScriptFooter(assets("vendor/datepicker/datepicker.min.js"));
        enqueueScriptFooter(assets("vendor/datatable/datatables.js"));

        enqueueStyleHeader(assets("vendor/datepicker/datepicker.min.css"));
        enqueueStyleHeader(assets("vendor/datatable/datatables.css"));


        $uModel      = new \App\Models\Users();
        $accessUsers = $uModel->adminAccessUsers();
        $onlineUsers = UserShell::onlineUsers();
        $adminRole   = getAdminRole();

        if ($adminRole !== "admin") {
            if (!empty($accessUsers)) {
                foreach ($onlineUsers  as $username => $users) {
                    if (!in_array($username, $accessUsers)) {
                        unset($onlineUsers[$username]);
                    }
                }
            } else {
                $onlineUsers = [];
            }

            ksort($onlineUsers);
        }

        $viewData = [];
        $viewData["pageTitle"]      = "کاربران آنلاین";
        $viewData["viewContent"]    = "users/online.php";
        $viewData["activeMenu"]     = "online-users";
        $viewData["activePage"]     = "online-users";
        $viewData["onlineUsers"]    = $onlineUsers;



        $this->render($viewData);
    }


    public function ajaxViewAdd($request, $response, $args)
    {
        $viewData = [];
        $viewData['viewContent']   = 'users/form.php';
        return $this->renderAjxView($viewData);
    }

    public function ajaxViewBulkAdd($request, $response, $args)
    {
        $viewData = [];
        $viewData['viewContent']   = 'users/bulk-form.php';
        return $this->renderAjxView($viewData);
    }

    /** the logged-in reseller, or null when a manager is logged in */
    private function agent()
    {
        $me = Agency::me();
        return ($me && !Agency::isAdmin($me)) ? $me : null;
    }

    private function fail($response, $message, $status = 400)
    {
        return $response->withStatus($status)->withJson(["status" => "error", "messages" => [$message]]);
    }

    /** the account, but only when the logged-in person is allowed to touch it */
    private function ownedUser($id)
    {
        $uModel   = new \App\Models\Users();
        $userInfo = $uModel->getInfo(intval($id));
        if ($userInfo && Agency::canAccessOwner($userInfo->admin_uname)) {
            return $userInfo;
        }
        return false;
    }

    public function ajaxViewEdit($request, $response, $args)
    {
        $viewData   = [];
        $userInfo   = $this->ownedUser($args["id"]);

        if ($userInfo) {
            $viewData['userValues']    = $userInfo;
            $viewData['viewContent']   = 'users/form.php';
            $viewData['refrence']      = $request->getQueryParam("ref");
            return $this->renderAjxView($viewData);
        } else {
            $viewData['viewContent']   = 'notfound-modal.php';
        }
        return $this->renderAjxView($viewData);
    }

    public function ajaxViewDetails($request, $response, $args)
    {
        $viewData   = [];
        $userInfo   = $this->ownedUser($args["id"]);
        if ($userInfo) {
            $viewData['userValues']    = $userInfo;
            $viewData['viewContent']   = 'users/details.php';
            return $this->renderAjxView($viewData);
        } else {
            $viewData['viewContent']   = 'notfound-modal.php';
        }
        return $this->renderAjxView($viewData);
    }

    /**
     * The bot may send the cap in bytes instead of GB (0.049 GB arrives as 52613349).
     * No real plan is above a million GB, so such a value is read as bytes.
     */
    private function normalizeTraffic($pdata)
    {
        if (is_array($pdata) && isset($pdata['traffic']) && is_numeric($pdata['traffic']) && (float) $pdata['traffic'] > 1000000) {
            $pdata['traffic'] = round((float) $pdata['traffic'] / 1073741824, 6);
        }
        return $pdata;
    }

    public function ajaxAddUser($request, $response, $args)
    {
        $uid       = $request->getAttribute('uid');
        $pdata     = $request->getParsedBody();
        $pdata     = $this->normalizeTraffic($pdata);
        $agent     = $this->agent();

        try {
            if ($agent) {
                $pdata = Sales::applyPlan($agent, $pdata);
            }
            $result = \App\Validations\Users::save($pdata);
            if ($result["status"] == "error") {
                return $response->withStatus(400)->withJson($result);
            }

            $uModel = new \App\Models\Users();
            if ($agent) {
                Sales::create($agent, $pdata, $uModel, $uid);
            } else {
                $uModel->saveUsers($pdata, $uid);
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        } catch (\RuntimeException $err) {
            // e.g. the node could not be reached: say it
            return $this->fail($response, $err->getMessage());
        } catch (\Exception $err) {
            return $this->fail($response, "در افزودن کاربر خطایی رخ داد. لطفا دوباره امتحان کنید");
        }
    }

    /** move an account to another server (0 = this server); managers only */
    public function ajaxMoveUser($request, $response, $args)
    {
        if ($this->agent() || getAdminRole() !== "admin") {
            return $this->fail($response, "دسترسی ندارید", 403);
        }
        $pdata = (array) $request->getParsedBody();
        $row   = db('users')->where('id', (int) $args['id'])->first();
        if (!$row) {
            return $this->fail($response, "کاربر یافت نشد", 404);
        }
        try {
            \App\Libraries\Nodes::moveUser($row, isset($pdata['node_id']) ? (int) $pdata['node_id'] : 0);
        } catch (\Throwable $e) {
            return $this->fail($response, $e->getMessage());
        }
        return $response->withStatus(200)->withJson(["status" => "success"]);
    }

    public function ajaxSaveRenewal($request, $response, $args)
    {
        $editId    = $args["id"];
        $pdata     = $request->getParsedBody();
        $agent     = $this->agent();

        try {
            if ($agent && !empty($pdata["plan_id"])) {
                $plan = Agency::plan($pdata["plan_id"]);
                if ($plan) {
                    $pdata["renewal_days"] = $plan["days"];
                }
            }
            $result = \App\Validations\Users::renewal($pdata, $editId);
            if ($result["status"] == "error") {
                return $response->withStatus(400)->withJson($result);
            }

            $uModel = new \App\Models\Users();
            if ($agent) {
                Sales::renew($agent, $uModel->getInfo($editId), $pdata, $uModel);
            } else {
                $uModel->renewalUsers($pdata, $editId);
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        } catch (\Exception $err) {
            return $this->fail($response, "در تمدید کاربر خطایی رخ داد. لطفا دوباره امتحان کنید");
        }
    }

    public function ajaxAddBulkUsers($request, $response, $args)
    {
        $pdata     = $request->getParsedBody();
        $agent     = $this->agent();

        try {
            if ($agent) {
                $pdata = Sales::applyPlan($agent, $pdata);
            }
            $result = \App\Validations\Users::bulkUsers($pdata);
            if ($result["status"] == "error") {
                return $response->withStatus(400)->withJson($result);
            }

            $uModel = new \App\Models\Users();
            $added  = $agent ? Sales::bulk($agent, $pdata, $uModel) : $uModel->createBulkUsers($pdata);
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        }

        if ($added) {
            $message = "تعداد $added کاربر با موفقیت افزوده شد";
            return $response->withStatus(200)->withJson(["messages" => $message]);
        }
        $why = !empty($uModel->bulkErrors) ? " (" . implode(" | ", array_slice($uModel->bulkErrors, 0, 3)) . ")" : "";
        return $response->withStatus(400)->withJson(["messages" => "متاسفانه هیچ کاربری اضافه نشد" . $why]);
    }

    public function ajaxEditUser($request, $response, $args)
    {
        $editId    = $args["id"];
        $uid       = $request->getAttribute('uid');
        $pdata     = $request->getParsedBody();
        $pdata     = $this->normalizeTraffic($pdata);
        $agent     = $this->agent();
        $result    = \App\Validations\Users::save($pdata, $editId);
        if ($result["status"] == "error") {
            return $response->withStatus(400)->withJson($result);
        }

        $uModel = new \App\Models\Users();
        try {
            if ($agent) {
                Sales::edit($agent, $uModel->getInfo($editId), $pdata, $uModel, $uid);
            } else {
                $uModel->saveUsers($pdata, $uid, $editId);
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        } catch (\Exception $err) {
            return $this->fail($response, "در ویرایش کاربر خطایی رخ داد. لطفا دوباره امتحان کنید");
        }
    }

    public function ajaxDeleteUser($request, $response, $args)
    {
        $uid       = $request->getAttribute('uid');
        $userInfo  = $this->ownedUser($args["id"]);
        if (!$userInfo) {
            return $this->fail($response, "اطلاعات کاربر یافت نشد");
        }

        $uModel = new \App\Models\Users();
        $agent  = $this->agent();
        try {
            if ($agent) {
                Sales::delete($agent, $userInfo, $uModel, $uid);
            } else {
                Agency::refundOnDelete($userInfo);
                $uModel->deleteUser($userInfo->id, $uid);
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        }

        return $response->withStatus(200);
    }

    public function ajaxDeleteBulkUsers($request, $response, $args)
    {
        $uid       = $request->getAttribute('uid');
        $pdata     = $request->getParsedBody();
        $result    = \App\Validations\Users::deleteBulk($pdata);
        if ($result["status"] == "error") {
            return $response->withStatus(400)->withJson($result);
        }

        $uModel = new \App\Models\Users();
        $agent  = $this->agent();
        try {
            // check everything first so a refused batch changes nothing
            $targets = [];
            foreach ($pdata["users"] as $userId) {
                $userInfo = $this->ownedUser($userId);
                if (!$userInfo) {
                    return $this->fail($response, "یکی از اکانت‌های انتخابی متعلق به شما نیست");
                }
                $targets[] = $userInfo;
            }
            if ($agent) {
                Agency::requirePerm($agent, 'delete');
            }
            foreach ($targets as $userInfo) {
                if ($agent) {
                    Sales::delete($agent, $userInfo, $uModel, $uid);
                } else {
                    Agency::refundOnDelete($userInfo);
                    $uModel->deleteUser($userInfo->id, $uid);
                }
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        }
        return $response->withStatus(200);
    }

    /** Delete every expired account (date or traffic) inside the caller's scope. dry=1 only counts. */
    public function ajaxPurgeExpired($request, $response, $args)
    {
        $uid   = $request->getAttribute('uid');
        $pdata = (array) $request->getParsedBody();
        $dry   = !empty($pdata['dry']);
        $days  = isset($pdata['older_days']) ? max(0, (int) $pdata['older_days']) : 0;
        $agent = $this->agent();

        if (!empty($pdata['never'])) {
            // accounts that never connected (no start date) and used no traffic, created at least $days days ago
            $query = db('users')->where('start_date', 0)
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')->from('traffics')->whereColumn('traffics.username', 'users.username')->where('traffics.total', '>', 0);
                });
            if ($days > 0) {
                $query->where('ctime', '<', time() - $days * 86400);
            }
        } else {
            $query = db('users')->whereIn('status', ['expiry_date', 'expiry_traffic']);
            if ($days > 0) {
                $query->where('end_date', '<', time() - $days * 86400);
            }
        }
        $scope = Agency::scopeUsernames(container()->userInfo);
        if ($scope !== null) {
            if (empty($scope)) {
                return $response->withStatus(200)->withJson(["status" => "success", "count" => 0]);
            }
            $query->whereIn('admin_uname', $scope);
        }
        $rows = $query->select('id', 'username')->limit(5000)->get();

        if ($dry) {
            return $response->withStatus(200)->withJson(["status" => "success", "count" => count($rows)]);
        }

        $uModel = new \App\Models\Users();
        $done   = 0;
        try {
            if ($agent) {
                Agency::requirePerm($agent, 'delete');
            }
            @set_time_limit(0);
            @ignore_user_abort(true);
            foreach ($rows as $row) {
                // the query already limited the rows to what this person may delete
                try {
                    \App\Libraries\Nodes::hint($row->username, (int) db('users')->where('id', $row->id)->value('node_id'));
                    db('users')->where('id', $row->id)->delete();
                    \App\Models\Traffics::where('username', $row->username)->delete();
                    \App\Libraries\UserShell::deleteUser($row->username);
                } catch (AgencyException $err) {
                    throw $err;
                } catch (\Throwable $e) {
                    // one odd account must not stop the rest
                }
                $done++;
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        }
        Agency::log(!empty($pdata['never']) ? 'user.purge_never' : 'user.purge', null, ['deleted' => $done]);
        return $response->withStatus(200)->withJson(["status" => "success", "count" => $done]);
    }

    /** stepped fair-use speed limit: current settings (managers only) */
    public function ajaxFairUseGet($request, $response, $args)
    {
        if ($this->agent() || getAdminRole() !== "admin") {
            return $this->fail($response, "دسترسی ندارید", 403);
        }
        $st = \App\Libraries\FairUse::state();
        return $response->withStatus(200)->withJson([
            "status"      => "success",
            "settings"    => \App\Libraries\FairUse::settings(),
            "limited_now" => \App\Libraries\FairUse::countLimited(),
            "limited_online" => isset($st["users"]) ? (int) $st["users"] : 0,
            "checked_at"  => isset($st["ts"]) ? (int) $st["ts"] : 0,
            "error"       => isset($st["error"]) ? (string) $st["error"] : "",
            "calc_traffic" => (int) \App\Models\Settings::getSetting("calc_traffic") !== 0,
        ]);
    }

    public function ajaxFairUseSave($request, $response, $args)
    {
        if ($this->agent() || getAdminRole() !== "admin") {
            return $this->fail($response, "دسترسی ندارید", 403);
        }
        $pdata = $request->getParsedBody();
        try {
            $s = \App\Libraries\FairUse::save(is_array($pdata) ? $pdata : []);
        } catch (\Throwable $e) {
            return $this->fail($response, $e->getMessage());
        }
        return $response->withStatus(200)->withJson(["status" => "success", "settings" => $s]);
    }

    public function ajaxUsersList($request, $response, $args)
    {
        $pdata    = $request->getParsedBody();
        $uModel   = new \App\Models\Users($this);
        $uid      = $request->getAttribute('uid');

        $result   = $uModel->dataTableList($pdata, $uid);
        return $response->withStatus(200)->withJson($result);
    }


    public function ajaxToggleUserActive($request, $response, $args)
    {
        $uid       = $request->getAttribute('uid');
        $userInfo  = $this->ownedUser($args["id"]);
        if (!$userInfo) {
            return $this->fail($response, "اطلاعات کاربر یافت نشد");
        }

        $uModel = new \App\Models\Users();
        $agent  = $this->agent();
        try {
            if ($agent) {
                Sales::toggle($agent, $userInfo, $uModel, $uid);
            } else {
                $uModel->toggleActive($userInfo->id, $uid);
            }
        } catch (AgencyException $err) {
            return $this->fail($response, $err->getMessage());
        }
    }

    public function ajaxResetUserTraffic($request, $response, $args)
    {
        $uid       = $request->getAttribute('uid');
        $userInfo  = $this->ownedUser($args["id"]);
        if (!$userInfo) {
            return $this->fail($response, "اطلاعات کاربر یافت نشد");
        }

        $uModel = new \App\Models\Users();
        $uModel->resetTraffic($userInfo->id, $uid);
    }

    public function ajaxUsersOnlinesList($request, $response, $args)
    {
        $pdata    = $request->getParsedBody();
        $uModel   = new \App\Models\Users($this);
        $uid      = $request->getAttribute('uid');

        $result   = $uModel->dataTableList($pdata, $uid);
        return $response->withStatus(200)->withJson($result);
    }

    public function ajaxKillPidUsers($request, $response, $args)
    {
        $pdata    = $request->getParsedBody();
        if (empty($pdata["pids"]) || !is_array($pdata["pids"])) {
            return;
        }

        // only connections that really belong to an account this person may manage
        $scope   = Agency::scopeUsernames();
        $owners  = [];
        if ($scope !== null) {
            $uModel = new \App\Models\Users();
            $owners = array_flip($uModel->adminAccessUsers());
        }
        $allowed = [];
        foreach (UserShell::onlineUsers() as $username => $sessions) {
            if ($scope !== null && !isset($owners[$username])) {
                continue;
            }
            foreach ($sessions as $session) {
                // a session of a node account has a pid like "n3:1234"
                $allowed[(string) $session["pid"]] = $username;
            }
        }

        $pids = [];
        foreach ($pdata["pids"] as $pid) {
            $pid = (string) $pid;
            if (\App\Libraries\Nodes::parsePid($pid) === null) {
                $pid = (string) intval($pid);
                if (intval($pid) <= 1) {
                    continue;
                }
            }
            if (isset($allowed[$pid])) {
                $pids[] = $pid;
                if ($this->agent()) {
                    Agency::log('user.kill', $allowed[$pid]);
                }
            }
        }
        if ($pids) {
            UserShell::killUsers($pids);
        }
    }
}
