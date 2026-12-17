import ipaddress
from pathlib import Path
import runpy
import subprocess
import unittest
from unittest.mock import patch


check = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'bin/check-production'))['check']


class CheckProductionTest(unittest.TestCase):
    def setUp(self):
        self.target = ipaddress.ip_address('192.0.2.1')
        self.location = 'https://crm.borkaborka.ru/api/healthz'
        self.health = '{"status":"ok"}'
        self.origin = 'https://localhost'

    def response(self, args, **kwargs):
        self.assertNotIn('--insecure', args)
        self.assertNotIn('--location', args)
        url = args[-1]
        headers = ''
        body = ''
        if url.startswith('http:'):
            headers = 'Location: ' + self.location
            status = '301'
        elif url.endswith('/api/healthz'):
            body = self.health
            status = '200'
        else:
            self.assertEqual(args[args.index('--request') + 1], 'OPTIONS')
            headers = ('Access-Control-Allow-Origin: ' + self.origin + '\r\n'
                       'Access-Control-Allow-Methods: GET, POST, PUT, DELETE\r\n'
                       'Access-Control-Allow-Headers: Authorization, X-Requested-With, Content-Type')
            status = '204'
        Path(args[args.index('--dump-header') + 1]).write_text(headers)
        Path(args[args.index('--output') + 1]).write_text(body)
        return status

    def test_ip_check_preserves_host_and_pins_both_ports(self):
        with patch.object(subprocess, 'check_output', side_effect=self.response) as mock:
            check(self.target, android=True)
        pins = [call.args[0][call.args[0].index('--resolve') + 1] for call in mock.call_args_list]
        self.assertEqual(pins, ['crm.borkaborka.ru:80:192.0.2.1', 'crm.borkaborka.ru:443:192.0.2.1',
                                'crm.borkaborka.ru:443:192.0.2.1'])

    def test_dns_check_uses_public_records(self):
        with patch.object(subprocess, 'check_output', side_effect=self.response) as mock:
            check(None)
        self.assertEqual(mock.call_count, 2)
        for call in mock.call_args_list:
            self.assertNotIn('--resolve', call.args[0])

    def test_wrong_host_does_not_pass(self):
        self.location = 'https://another.example/api/healthz'
        with patch.object(subprocess, 'check_output', side_effect=self.response), self.assertRaises(SystemExit):
            check(self.target, android=True)

    def test_unhealthy_database_does_not_pass(self):
        self.health = '{"status":"unavailable"}'
        with patch.object(subprocess, 'check_output', side_effect=self.response), self.assertRaises(SystemExit):
            check(self.target, android=True)

    def test_missing_android_access_does_not_pass(self):
        self.origin = ''
        with patch.object(subprocess, 'check_output', side_effect=self.response), self.assertRaises(SystemExit):
            check(self.target, android=True)
