# Jenkinsfile — Phase 15e: Jenkins is the single CI truth.
# This is a declarative pipeline that delegates all logic to bin/ci scripts.
# Required Jenkins credential: GHCR_TOKEN (ID as configured in Jenkins credentials binding)
#   — do NOT store the token in source control; bind via withCredentials below.
#
# Stages (in order):
#   1. checkout    — checkout source
#   2. install     — composer install + npm ci
#   3. quality     — Pint lint + PHPStan type check
#   4. test        — run pest against a throwaway Postgres container
#   5. docker-build-push — build + push Docker image to GHCR
#
# The GHCR_TOKEN is bound from Jenkins credentials at runtime using withCredentials.
# To configure: add a credential of type "Secret text" in Jenkins with ID "GHCR_TOKEN"
# and reference it as shown below.

pipeline {
    agent any

    environment {
        // GHCR credentials are injected by Jenkins at runtime.
        // The credential ID "GHCR_TOKEN" must exist in Jenkins credentials.
        GHCR_TOKEN = credentials('GHCR_TOKEN')
        // GHCR_REPO is REQUIRED (format <owner>/<repo>), pushed to ghcr.io.
        // Set via Jenkins job-level environment variable (see Phase 15f deploy runbook).
        // GHCR_REGISTRY is optional (defaults to ghcr.io).
    }

    stages {
        stage('checkout') {
            steps {
                checkout scm
            }
        }

        stage('install') {
            steps {
                sh 'bin/ci/install.sh'
                // Alternatively, delegate to bin/ci scripts inline:
                // sh 'composer install'
                // sh 'npm ci'
            }
        }

        stage('quality') {
            steps {
                sh 'bin/ci/lint.sh'
                sh 'bin/ci/types.sh'
            }
        }

        stage('test') {
            steps {
                sh 'bin/ci/test-postgres.sh'
            }
        }

        stage('docker-build-push') {
            steps {
                sh 'bin/ci/docker-build-push.sh'
            }
        }
    }

    post {
        always {
            echo 'Pipeline complete.'
        }
        failure {
            echo 'Pipeline failed. Check logs above.'
        }
    }
}
