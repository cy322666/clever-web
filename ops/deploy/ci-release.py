#!/usr/bin/python3 -I
"""Run only the tested GitHub release for this production checkout."""
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path, PurePosixPath
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from zipfile import ZipFile

REPO = "cy322666/clever-web"
CHECKOUT = Path("/srv/clever-web")
WORKFLOW = ".github/workflows/deploy-prod.yml"
ASSET_DIRS = (PurePosixPath("application/public/build"), PurePosixPath("application/bootstrap/workflow-runtime"))


class HttpsRedirect(HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, newurl):
        if urlsplit(newurl).scheme != "https":
            raise ValueError("GitHub artifact redirect must use HTTPS")
        return super().redirect_request(request, fp, code, msg, headers, newurl)


def github(path, token):
    request = Request(f"https://api.github.com/repos/{REPO}/actions/{path}", headers={
        "Accept": "application/vnd.github+json", "User-Agent": "clever-web-deploy",
        "X-GitHub-Api-Version": "2022-11-28",
    })
    # GitHub redirects archive downloads to signed storage. The API token stays at api.github.com.
    request.add_unredirected_header("Authorization", "Bearer " + token)
    return build_opener(HttpsRedirect()).open(request, timeout=60)


def metadata(path, token):
    with github(path, token) as response:
        return json.load(response)


def tested_artifact(run_id, sha, branch, token):
    run = metadata(f"runs/{run_id}", token)
    if (run["path"] != WORKFLOW or run["head_sha"] != sha or run["head_branch"] != branch
            or run["event"] not in ("push", "workflow_dispatch") or run["status"] != "in_progress"
            or run["head_repository"]["full_name"] != REPO):
        raise ValueError("Run does not match the active production workflow and commit")
    jobs = metadata(f"runs/{run_id}/jobs?filter=all&per_page=100", token)["jobs"]
    if not any(job["name"] == "Run Tests" and job["conclusion"] == "success" for job in jobs):
        raise ValueError("The CI test job has not passed")
    name = f"clever-release-{sha}"
    artifacts = metadata(f"runs/{run_id}/artifacts?name={name}", token)["artifacts"]
    matches = [artifact for artifact in artifacts if artifact["name"] == name and not artifact["expired"]]
    if len(matches) != 1:
        raise ValueError("Expected one tested build for this release")
    return matches[0]


def fetch_build(artifact, token, stage):
    archive = stage / "build.zip"
    digest = hashlib.sha256()
    with github(f"artifacts/{int(artifact['id'])}/zip", token) as response, archive.open("xb") as output:
        while chunk := response.read(1024 * 1024):
            digest.update(chunk)
            output.write(chunk)
    if "sha256:" + digest.hexdigest() != artifact["digest"]:
        raise ValueError("Downloaded build does not match the GitHub artifact digest")

    with ZipFile(archive) as zip_file, zip_file.open("clever-release.tar.gz") as packed:
        with tarfile.open(fileobj=packed, mode="r|gz") as tar:
            for item in tar:
                path = PurePosixPath(item.name)
                if path == PurePosixPath("ops/deploy/prepare-ssh.sh"):
                    continue
                if (".." in path.parts or not any(path.is_relative_to(root) for root in ASSET_DIRS)
                        or not (item.isdir() or item.isreg())):
                    raise ValueError("Unexpected file in release assets")
                destination = stage / path
                if item.isdir():
                    destination.mkdir(parents=True, exist_ok=True)
                else:
                    destination.parent.mkdir(parents=True, exist_ok=True)
                    with tar.extractfile(item) as source, destination.open("xb") as output:
                        shutil.copyfileobj(source, output)


def main():
    os.umask(0o022)
    raw = sys.stdin.buffer.readline(8193)
    if len(raw) > 8192:
        raise ValueError("Invalid deployment request")
    request = json.loads(raw)
    if not isinstance(request, dict) or set(request) != {"run", "sha", "token", "migrate"}:
        raise ValueError("Invalid deployment request")
    run_id, sha, token, migrate = (request[key] for key in ("run", "sha", "token", "migrate"))
    if not (isinstance(run_id, str) and re.fullmatch(r"[1-9][0-9]{0,19}", run_id)
            and isinstance(sha, str) and re.fullmatch(r"[0-9a-f]{40}", sha)
            and isinstance(token, str) and re.fullmatch(r"[A-Za-z0-9._-]+", token)
            and migrate in ("true", "false")):
        raise ValueError("Invalid deployment request")
    git = ["/usr/bin/git", "-C", str(CHECKOUT)]
    branch = subprocess.check_output(git + ["branch", "--show-current"], text=True).strip()
    if branch not in ("master", "main"):
        raise ValueError("Production checkout must be on a release branch")
    artifact = tested_artifact(run_id, sha, branch, token)
    subprocess.run(git + ["fetch", "origin", branch], stdin=subprocess.DEVNULL, check=True)
    if subprocess.check_output(git + ["rev-parse", "FETCH_HEAD"], text=True).strip() != sha:
        raise ValueError("A newer release is already on the production branch")

    with tempfile.TemporaryDirectory(prefix="clever-ci-release-") as directory:
        stage = Path(directory)
        fetch_build(artifact, token, stage)
        print("Verified the GitHub artifact and CI result for", sha, flush=True)
        script = stage / "production.sh"
        with script.open("xb") as output:
            subprocess.run(git + ["show", f"{sha}:ops/deploy/production.sh"], stdout=output, check=True)
        subprocess.run(["/bin/bash", str(script), sha, branch, str(CHECKOUT), str(stage / "application"),
                        "https://app.clevercrm.pro", migrate], stdin=subprocess.DEVNULL, check=True)


if __name__ == "__main__":
    try:
        main()
    except HTTPError as error:
        sys.exit(f"GitHub artifact API returned HTTP {error.code}")
    except URLError:
        sys.exit("Cannot reach the GitHub artifact service")
    except (KeyError, TypeError, ValueError, OSError, subprocess.CalledProcessError) as error:
        sys.exit(str(error))
